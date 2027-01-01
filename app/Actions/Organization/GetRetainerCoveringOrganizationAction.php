<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\GroupPlaceCover;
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
// SCRUM-595: a group is covered differently -- an organisation pays a group's listed price for a member's place, split
// among its counsellors like the member's own payment, so no counsellor's terms come into it. A member of a group is
// covered iff their organisation's retainer covers them and GroupPlaceCover allows it (the group accepts organisation-
// sponsored members, group therapy is included, the member didn't create the group, and the place's price is within the
// organisation's group place cap). Counsellors who join later are covered with no terms. A one-to-one therapy is
// unchanged: covered through its counsellor's terms with the organisation.
class GetRetainerCoveringOrganizationAction extends Action
{
    // $session: the group session being paid for or billed, when there is one -- its price is the one checked against the
    // organisation's cap (an in-person session of a per-session group may cost more).
    public function execute(Therapy|GroupTherapy $therapy, User $user, ?Session $session = null): ?Organization
    {
        if ($therapy instanceof GroupTherapy) {
            return $this->coveringOrganization($this->coverageFor($user), $therapy, $user, $session);
        }

        $counsellorIds = $this->counsellorIdsOf($therapy);

        if ($counsellorIds->isEmpty()) {
            return null;
        }

        return $this->coveringOrganization($this->coverageFor($user, $counsellorIds), $therapy, $user);
    }

    // In the order execute() always took them: [['organization' => Organization, 'counsellorIds' => Collection,
    // 'includesGroups' => bool, 'config' => OrganizationMemberBillingConfig]] -- includesGroups: the member's billing config
    // covers group therapy (SCRUM-596); config: that billing config (SCRUM-595's group place cap is on it).
    // $onlyCounsellorIds: just the organisations covering them with one of these counsellors (execute()'s
    // question, as narrow as it always was); null for every one (a page of cards, or a group -- SCRUM-595: a group's
    // cover needs no counsellor with terms, so counsellorIds may be empty).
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
                    'includesGroups' => (bool) $member->currentBillingConfig()?->include_group_therapies,
                    'config' => $member->currentBillingConfig(),
                ];
            })
            ->values();
    }

    // Which organisation in $coverage (the member's, coverageFor($member)) covers $therapy. A one-to-one therapy: one with
    // terms with its counsellor. A group (SCRUM-595): the first GroupPlaceCover allows -- no counsellor's terms. Otherwise
    // the retainer neither opens the group's payment gate nor is billed for it (RecordOrganizationInvoiceLineForSessionAction).
    public function coveringOrganization(Collection $coverage, Therapy|GroupTherapy $therapy, User $member, ?Session $session = null): ?Organization
    {
        if ($therapy instanceof GroupTherapy) {
            return $coverage->first(fn (array $entry) => GroupPlaceCover::refusal($therapy, $member, $entry['config'], $session) === null)['organization'] ?? null;
        }

        $counsellorIds = $this->counsellorIdsOf($therapy)->map(fn ($id) => (int) $id);

        return $coverage->first(fn (array $entry) => $entry['counsellorIds']->intersect($counsellorIds)->isNotEmpty())['organization'] ?? null;
    }

    // SCRUM-595: why no retainer of the member's covers their place in $group, when one would have but for the group's own
    // creator being them or the organisation's cap (GroupPlaceCover::TOLD) -- for the page to say so. Null otherwise.
    public function groupRefusalToTell(Collection $coverage, GroupTherapy $group, User $member, ?Session $session = null): ?string
    {
        if ($this->coveringOrganization($coverage, $group, $member, $session)) {
            return null;
        }

        return $coverage
            ->map(fn (array $entry) => GroupPlaceCover::refusal($group, $member, $entry['config'], $session))
            ->first(fn (?string $reason) => in_array($reason, GroupPlaceCover::TOLD, true));
    }

    // A therapy's one counsellor.
    private function counsellorIdsOf(Therapy $therapy): Collection
    {
        return collect([$therapy->counsellor?->id])->filter();
    }
}
