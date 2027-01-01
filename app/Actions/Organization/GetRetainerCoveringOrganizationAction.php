<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\OrganizationsFeature;
use Illuminate\Support\Collection;

// TT-7.3b-k/SCRUM-242: extracted from EnsureStrictPaymentGateSatisfiedAction's own
// isRetainerCoveredByAnOrg() (SCRUM-237) so the client-facing disclosure UI can ask the identical
// question -- "is this specific engagement covered by an org on a retainer basis" -- without a
// second, drifting copy of the same query. Returns the covering Organization (never a boolean)
// since the disclosure UI needs its name; EnsureStrictPaymentGateSatisfiedAction only needs
// whether the result is non-null.
//
// TT-7.5b-b2/SCRUM-266 (architect finding, mandatory): widened to GroupTherapy, which has no
// `counsellor` singular relation (only `counsellors()`/`activeCounsellors()`) -- the original
// `$therapy->counsellor` read would throw a hard TypeError the first time this ran for a
// strict-gated GroupTherapy via EnsureStrictPaymentGateSatisfiedAction. (Its "covered via ANY of the
// group's active counsellors" rule is replaced by SCRUM-595's, below.)
//
// SCRUM-180: split into coverageFor() (one query per viewer: every organisation whose retainer covers them,
// and the counsellors it covers them with) and coveringOrganization() (which of those covers a given
// engagement), so a page of cards asks once per viewer, not once per card (ResolveTherapySponsorAction).
// execute() is the two together, so the payment gate and the badge can't drift apart.
//
// SCRUM-616 (the product owner's decision, 2027-01-01): a retainer covers one-to-one therapy only -- with a counsellor the
// organisation has terms with, as before. It never covers a place in a group (SCRUM-595's group cover through the retainer
// is gone): group places are paid per use only ("Paid by <organisation>", GetOrganizationsPayingForGroupPlaceAction). So
// every surface that asks here -- the payment gate, the invoice lines, the rosters, the sponsor badge, the pages' "covered"
// labels -- sees a group as not covered. A member may also turn the cover down for one therapy
// (Therapy::organization_cover_declined_at, DeclineTherapyOrganizationCoverAction): from then on it isn't covered either --
// except (review) a session of a therapy paid per session that had started before the choice, which stays covered (it is
// billed to the organisation when held, and the client isn't gated in it): coveredDespiteDecline().
class GetRetainerCoveringOrganizationAction extends Action
{
    // A group is never covered (SCRUM-616); it is accepted here so callers needn't ask first. $session: the session being
    // asked about, when there is one (a declined therapy's sessions that started before the choice stay covered).
    public function execute(Therapy|GroupTherapy $therapy, User $user, ?Session $session = null): ?Organization
    {
        if ($therapy instanceof GroupTherapy) {
            return null;
        }

        $counsellorIds = $this->counsellorIdsOf($therapy);

        if ($counsellorIds->isEmpty()) {
            return null;
        }

        return $this->coveringOrganization($this->coverageFor($user, $counsellorIds), $therapy, $user, $session);
    }

    // In the order execute() always took them: [['organization' => Organization, 'counsellorIds' => Collection]].
    // $onlyCounsellorIds: just the organisations covering them with one of these counsellors (execute()'s question, as
    // narrow as it always was); null for every one (a page of cards).
    public function coverageFor(User $user, ?Collection $onlyCounsellorIds = null): Collection
    {
        // SCRUM-600: while organisations are switched off no retainer covers anyone -- members pay as individuals from
        // their next session or payment (the payment gate, the "Paid by" badge and the invoice lines all ask here).
        if (! OrganizationsFeature::enabled()) {
            return collect();
        }

        $activeCounsellors = fn ($query) => $query
            ->where('status', OrganizationCounsellorStatusEnum::active->value)
            ->when($onlyCounsellorIds, fn ($query) => $query->whereIn('counsellor_id', $onlyCounsellorIds));

        return OrganizationMember::query()
            ->with([
                // Only their ids are read; kept off the organisation itself, so nothing later reads a
                // filtered relation as if it were all of them.
                'organization.organizationCounsellors' => fn ($query) => $activeCounsellors($query)->select(['id', 'organization_id', 'counsellor_id']),
                'latestBillingConfig',
            ])
            ->where('user_id', $user->id)
            ->where('status', OrganizationMemberStatusEnum::active->value)
            ->whereHas('organization', function ($query) {
                // Mirrors EnsureOrganizationCanPayForModelAction's own eligibility checks -- an
                // unverified or non-consumer org must not grant a free access bypass any more
                // than it could initiate a real charge.
                $query->where('is_consumer', true)->whereNotNull('verified_at');
            })
            ->get()
            ->filter(fn (OrganizationMember $member) => $member->currentBillingConfig()?->mode === OrganizationMemberBillingModeEnum::retainer->value)
            ->map(function (OrganizationMember $member) {
                $counsellorIds = $member->organization->organizationCounsellors->pluck('counsellor_id')->map(fn ($id) => (int) $id);
                $member->organization->unsetRelation('organizationCounsellors');

                return [
                    'organization' => $member->organization,
                    'counsellorIds' => $counsellorIds,
                ];
            })
            ->values();
    }

    // Which organisation in $coverage (the member's, coverageFor($member)) covers $therapy: one with terms with its
    // counsellor. Never a group (SCRUM-616), and never a therapy whose client turned the cover down -- but for a session of
    // it that started before they did (coveredDespiteDecline).
    public function coveringOrganization(Collection $coverage, Therapy|GroupTherapy $therapy, User $member, ?Session $session = null): ?Organization
    {
        if ($therapy instanceof GroupTherapy || ($therapy->organizationCoverDeclined() && ! self::coveredDespiteDecline($therapy, $session))) {
            return null;
        }

        $counsellorIds = $this->counsellorIdsOf($therapy)->map(fn ($id) => (int) $id);

        return $coverage->first(fn (array $entry) => $entry['counsellorIds']->intersect($counsellorIds)->isNotEmpty())['organization'] ?? null;
    }

    // SCRUM-616 (review): a session of a therapy paid per session that started before its client turned the cover down is
    // still the organisation's -- the choice is "from the next session". A therapy paid once for the whole can only be
    // turned down before any session started (DeclineTherapyOrganizationCoverAction), so none of its sessions qualifies.
    public static function coveredDespiteDecline(Therapy $therapy, ?Session $session): bool
    {
        return $session !== null
            && $session->start_time !== null
            && data_get($therapy->payment_data, 'per') !== TherapyPerPaymentEnum::therapy->value
            && $therapy->organization_cover_declined_at !== null
            && $session->start_time->lt($therapy->organization_cover_declined_at);
    }

    // A therapy's one counsellor.
    private function counsellorIdsOf(Therapy $therapy): Collection
    {
        return collect([$therapy->counsellor?->id])->filter();
    }
}
