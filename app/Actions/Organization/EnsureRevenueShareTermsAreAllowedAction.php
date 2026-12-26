<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\OrganizationException;
use App\Models\Counsellor;
use App\Models\OrganizationCounsellor;
use App\Models\Request;
use Illuminate\Support\Carbon;

// SCRUM-541 (P8-1): whether terms carrying a revenue share (the organisation takes a % of the counsellor's personal
// earnings) may be proposed, countered or accepted on this affiliation. Terms without a share always pass.
//
// Two rules (documentation/provider-organisation-payouts-proposal.md, 4.1 and Q1b):
// - only a verified provider organisation that hasn't been deleted may take a share (Organization::canTakeRevenueShare);
// - a counsellor has at most one revenue-share agreement at a time -- refused while another organisation's ACTIVE
//   affiliation has a share in its latest agreed terms, or another organisation has a negotiation still pending whose
//   terms carry one (otherwise two could each get theirs accepted). Renegotiating with the same organisation is fine.
//   Only ACTIVE affiliations count for agreed terms: an ended one re-affiliated (OrganizationCounsellor::reaffiliate())
//   is PENDING again with its old rows, and its stale share must not block anyone -- new terms must be agreed first,
//   and those go through a pending request, which the second check covers.
//
// The second rule spans affiliations, so the CALLER runs it inside a transaction whose FIRST statement is
// lockCounsellor() -- before any plain read in it. Under MySQL's REPEATABLE READ the first plain read fixes the
// transaction's snapshot; taken earlier, the checks below would miss a share committed while this one waited for the
// lock (the same rule as EnsureCounsellorOfferCapAction.php:15-21 and EnsureDiscussionCanAcceptCounsellorAction.php:18-24).
// Every share path therefore locks the counsellor first, then the affiliation or the request.
//
// Both reasons for the one-share refusal get the same message (security review): the proposing organisation must not
// learn about another organisation's deal with the counsellor.
//
// SCRUM-551: a cooldown keeps the one-share rule from becoming a trap. A pending share offer holds the counsellor's one
// slot, so an organisation could keep one standing, and offer again the moment it was turned down, to keep the
// counsellor from agreeing a share with anyone else. Once the counsellor turns down (rejects) terms carrying a share
// that an organisation offered them, that organisation can't offer them a share again -- by proposal or counter-offer
// ($offeredByOrganization) -- for config('organization.revenue_share_rejection_cooldown_days'). Other organisations
// can; terms without a share always pass. Checked first, under the same counsellor lock: its message is about the
// organisation's own offer only, so it reveals nothing about anyone else's deal.
class EnsureRevenueShareTermsAreAllowedAction extends Action
{
    public function execute(OrganizationCounsellor $affiliation, ?int $revenueShareBps, bool $offeredByOrganization = false): void
    {
        if (is_null($revenueShareBps)) {
            return;
        }

        self::ensureOrganizationCanTakeShare($affiliation, $revenueShareBps);

        if ($offeredByOrganization && $until = self::cooldownEndsAt($affiliation)) {
            throw new OrganizationException(__('organizations.revenue_share.errors.cooling_off', [
                'date' => $until->translatedFormat('j F Y, H:i T'),
            ]), 422);
        }

        // Another organisation's affiliation still in force (not ended, organisation not deleted -- whereHas skips
        // trashed ones).
        $otherAffiliations = fn () => OrganizationCounsellor::query()
            ->where('counsellor_id', $affiliation->counsellor_id)
            ->where('organization_id', '!=', $affiliation->organization_id)
            ->whereHas('organization');

        $hasAgreedShare = $otherAffiliations()
            ->where('status', OrganizationCounsellorStatusEnum::active->value)
            ->whereHas('latestCompensation', fn ($query) => $query->whereNotNull('revenue_share_bps'))
            ->exists();

        // The share sits in the request's JSON `data`; filtered here rather than in SQL, since a JSON null reads as the
        // string "null" (not SQL NULL) in MySQL's json_unquote(). At most one pending negotiation per affiliation.
        $hasPendingShare = ! $hasAgreedShare && Request::query()
            ->where('type', RequestTypeEnum::organizationCounsellorCompensationChange->value)
            ->where('status', RequestStatusEnum::pending->value)
            ->where('for_type', OrganizationCounsellor::class)
            ->whereIn('for_id', $otherAffiliations()
                ->whereIn('status', [OrganizationCounsellorStatusEnum::active->value, OrganizationCounsellorStatusEnum::pending->value])
                ->select('id'))
            ->get(['id', 'data'])
            ->contains(fn (Request $request) => ! empty($request->data['revenueShareBps']));

        if ($hasAgreedShare || $hasPendingShare) {
            throw new OrganizationException(__('organizations.revenue_share.errors.unavailable'), 422);
        }
    }

    // SCRUM-551: when this affiliation's organisation may offer the counsellor a share again, or null if it may now. Only
    // the counsellor's own "no" counts: a request offered TO the counsellor (so by the organisation), REJECTED, and
    // answered by a person (responded_by_id, stamped only by RespondToRequestAction). A counter-offer also leaves the
    // request it replaces REJECTED, and so does an expired one (ExpireStaleCompensationRequestsAction) -- neither is
    // answered through RespondToRequestAction, so neither starts a cooldown. An organisation withdrawing or ending the
    // affiliation (INCONSEQUENCIAL) doesn't either. Any affiliation row between the two counts (a re-affiliation reuses
    // its row, but this doesn't rely on that).
    public static function cooldownEndsAt(OrganizationCounsellor $affiliation): ?Carbon
    {
        $days = (int) config('organization.revenue_share_rejection_cooldown_days');

        if ($days <= 0) {
            return null;
        }

        // The share sits in the request's JSON `data` -- filtered here, as above.
        $rejected = Request::query()
            ->where('type', RequestTypeEnum::organizationCounsellorCompensationChange->value)
            ->where('status', RequestStatusEnum::rejected->value)
            ->where('for_type', OrganizationCounsellor::class)
            ->whereIn('for_id', OrganizationCounsellor::query()
                ->where('counsellor_id', $affiliation->counsellor_id)
                ->where('organization_id', $affiliation->organization_id)
                ->select('id'))
            ->where('to_type', Counsellor::class)
            ->where('to_id', $affiliation->counsellor_id)
            ->whereNotNull('responded_by_id')
            ->where('responded_at', '>', now()->subDays($days))
            ->orderByDesc('responded_at')
            ->get(['id', 'data', 'responded_at'])
            ->first(fn (Request $request) => ! empty($request->data['revenueShareBps']) && ($request->data['resolvedBy'] ?? null) !== 'expiry');

        return $rejected?->responded_at->copy()->addDays($days);
    }

    // The cheap half on its own: propose and counter refuse an ineligible organisation before taking any lock (accept
    // re-checks it under the lock, through execute()).
    public static function ensureOrganizationCanTakeShare(OrganizationCounsellor $affiliation, ?int $revenueShareBps): void
    {
        if (! is_null($revenueShareBps) && ! $affiliation->organization?->canTakeRevenueShare()) {
            throw new OrganizationException(__('organizations.revenue_share.errors.not_allowed'), 422);
        }
    }

    // Serialises every revenue-share check-then-write for one counsellor, across all their affiliations. Must be the
    // first statement in the transaction (see above). withTrashed(): the lock is about the row, not whether the account
    // is still live -- that is decided elsewhere.
    public static function lockCounsellor(int $counsellorId): void
    {
        Counsellor::withTrashed()->whereKey($counsellorId)->lockForUpdate()->first(['id']);
    }
}
