<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Actions\Organization\EnsureUserIsOrganizationOwnerAction;
use App\DTOs\OrganizationAdminDTO;
use App\Exceptions\PayoutException;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;

// SCRUM-544 (P8-4): who may add or change an organisation's payout account -- an OWNER (not any admin: the money's
// destination is the riskiest thing an organisation sets, provider-organisation-payouts-proposal.md Q2/Q4), of a
// verified provider that hasn't been deleted (Organization::canTakeRevenueShare(), the same rule as agreeing a share).
// SetOrganizationPayoutAccountAction runs it before calling Paystack and again under the organisation's lock.
// SCRUM-553: and not within 72 hours of an owner or admin being removed or demoted (OrganizationAdminEvent).
class EnsureCanSetOrganizationPayoutAccountAction extends Action
{
    public function execute(?User $user, ?Organization $organization): void
    {
        // The same 403 whether or not the organisation exists (SCRUM-170/178): a deleted one is found by nobody but
        // the locked re-check, which then refuses it below.
        EnsureUserIsOrganizationOwnerAction::new()->execute(OrganizationAdminDTO::new()->fromArray([
            'user' => $user,
            'organization' => $organization,
        ]));

        if (! $organization->canTakeRevenueShare()) {
            throw new PayoutException('Only a verified provider organisation can set up a payout account.', 422);
        }

        // SCRUM-553: not for 72 hours after an owner or admin was removed or demoted -- someone who has just taken an
        // organisation over can't immediately point its money elsewhere while the people they pushed out can still
        // notice and contact support.
        if ($until = OrganizationAdminEvent::payoutAccountChangeBlockedUntil($organization->id)) {
            throw new PayoutException(self::cooldownMessage($until), 422);
        }
    }

    // "21 Dec 2026, 09:04 UTC" -- also how the dashboard and the roster notice show it.
    public static function utcLabel(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('j M Y, H:i').' UTC';
    }

    public static function cooldownMessage(DateTimeInterface $until): string
    {
        $hours = OrganizationAdminEvent::PAYOUT_ACCOUNT_COOLDOWN_HOURS;
        $when = self::utcLabel($until);

        return "An owner or admin of this organisation was removed or demoted in the last {$hours} hours, so the payout account can't be added or changed yet. You can try again from {$when}.";
    }
}
