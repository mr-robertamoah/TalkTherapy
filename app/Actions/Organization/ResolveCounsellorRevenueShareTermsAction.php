<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Models\Counsellor;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

// SCRUM-542 (P8-2): the revenue-share terms that apply to a counsellor's personal payment made at $at (the payment's
// transactions.created_at, when checkout started) -- or null: no organisation takes a share.
//
// Terms apply only when all of these hold (proposal section 5, step 1; SCRUM-541's rules):
// - the affiliation is ACTIVE now (an ended or still-pending one takes nothing);
// - the organisation may take a share now (Organization::canTakeRevenueShare(): verified, a provider, not deleted);
// - the affiliation's latest terms row IN EFFECT at $at (effective_from <= $at; latest by effective_from, then id --
//   latestCompensation's own order) carries a share above zero. Terms agreed after the payment started don't reach
//   back to it, and newer terms without a share end an older share;
// - never more than is agreed NOW (security review): the affiliation's current latest terms must carry a share too, and
//   the lower of the two applies -- the row with that lower share is the one returned (and recorded), so
//   share_bps always equals its terms row's. This covers an affiliation that ended and was re-affiliated
//   (OrganizationCounsellor::reaffiliate() reuses the row with its old terms): a share agreed before the ending can't
//   be taken from a payment once new terms without one (or with less) are in force.
//
// SCRUM-541 lets a counsellor agree a share with one organisation at a time, so at most one affiliation should
// qualify. If more ever do (terms in effect at $at that have since been replaced), the most recently effective terms
// win, so the choice is the same every time, and it is logged.
class ResolveCounsellorRevenueShareTermsAction extends Action
{
    public function execute(Counsellor $counsellor, CarbonInterface $at): ?OrganizationCounsellorCompensation
    {
        $candidates = OrganizationCounsellor::query()
            ->where('counsellor_id', $counsellor->id)
            ->where('status', OrganizationCounsellorStatusEnum::active->value)
            // A soft-deleted organisation is skipped here (whereHas applies its scope); the rest is checked below.
            ->whereHas('organization')
            ->with(['organization', 'latestCompensation'])
            ->get()
            ->filter(fn (OrganizationCounsellor $affiliation) => $affiliation->organization->canTakeRevenueShare())
            ->map(fn (OrganizationCounsellor $affiliation) => $this->termsApplying($affiliation, $at))
            ->filter()
            ->sortBy([
                fn (OrganizationCounsellorCompensation $a, OrganizationCounsellorCompensation $b) => $b->effective_from <=> $a->effective_from,
                fn (OrganizationCounsellorCompensation $a, OrganizationCounsellorCompensation $b) => $b->id <=> $a->id,
            ])
            ->values();

        // SCRUM-547 (review): logged at most once an hour per counsellor -- public pages (the profile, a therapy's payment
        // section) resolve terms on every view and mustn't flood the log.
        if ($candidates->count() > 1 && Cache::add("revshare-multi:{$counsellor->id}", true, now()->addHour())) {
            Log::warning('More than one organisation has revenue-share terms for this counsellor -- taking the most recently effective one.', [
                'counsellor_id' => $counsellor->id,
                'organization_counsellor_compensation_ids' => $candidates->pluck('id')->all(),
            ]);
        }

        return $candidates->first();
    }

    // The terms row whose share applies on this affiliation -- the lower share of the terms in effect at $at and the
    // terms in force now (the one in effect at $at on a tie) -- or null when either carries none.
    private function termsApplying(OrganizationCounsellor $affiliation, CarbonInterface $at): ?OrganizationCounsellorCompensation
    {
        $current = $affiliation->latestCompensation;

        if (! self::hasShare($current)) {
            return null;
        }

        $atCheckout = $affiliation->compensations()
            ->where('effective_from', '<=', $at)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if (! self::hasShare($atCheckout)) {
            return null;
        }

        $terms = $current->revenue_share_bps < $atCheckout->revenue_share_bps ? $current : $atCheckout;

        return $terms->setRelation('organizationCounsellor', $affiliation);
    }

    private static function hasShare(?OrganizationCounsellorCompensation $terms): bool
    {
        return ($terms?->revenue_share_bps ?? 0) > 0;
    }
}
