<?php

namespace App\Actions\Organization\Payout;

use App\Actions\Action;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;

// SCRUM-545 (P8-5): why an organisation's payouts are held, or null when they aren't
// (provider-organisation-payouts-proposal.md section 8). Earnings keep building up while held; nothing is lost, and
// nothing is netted against what the organisation owes. THE rule, used when a payout is started
// (TriggerOrganizationPayoutAction, under the organisation's lock), again just before it is sent
// (ProcessOrganizationPayoutJob, under the organisation's and the account's locks), and to explain the hold on the
// dashboard and the admin payouts page. A counsellor's suspension holds only that counsellor's own payouts, never this.
//
// One code per hold, checked in this order; message() gives the sentence shown for it.
class GetOrganizationPayoutHoldAction extends Action
{
    // Not verified, soft-deleted, or no longer a provider (Organization::canTakeRevenueShare(), the P8-1 rule).
    public const NOT_ELIGIBLE = 'not_eligible';

    // Billing suspended -- only ever set by a failed retainer invoice settlement (UpdateOrganizationInvoiceStatusAction),
    // and lifted only by a platform administrator.
    public const BILLING_SUSPENDED = 'billing_suspended';

    public const NO_ACCOUNT = 'no_account';

    // Waiting for review, or rejected.
    public const ACCOUNT_NOT_APPROVED = 'account_not_approved';

    // Approved, but still inside the wait after approval (OrganizationPayoutAccount::isUsableForPayouts()).
    public const ACCOUNT_WAITING = 'account_waiting';

    // SCRUM-546: every hold code, in the order checked.
    public const HOLDS = [self::NOT_ELIGIBLE, self::BILLING_SUSPENDED, self::NO_ACCOUNT, self::ACCOUNT_NOT_APPROVED, self::ACCOUNT_WAITING];

    public function execute(Organization $organization, ?OrganizationPayoutAccount $account): ?string
    {
        return match (true) {
            ! $organization->canTakeRevenueShare() => self::NOT_ELIGIBLE,
            $organization->isBillingSuspended() => self::BILLING_SUSPENDED,
            is_null($account) => self::NO_ACCOUNT,
            ! $account->isApproved() => self::ACCOUNT_NOT_APPROVED,
            ! $account->isUsableForPayouts() => self::ACCOUNT_WAITING,
            default => null,
        };
    }

    // Code review: the reason stored on a payout the job didn't send (organization_payouts.failure_reason, shown to
    // platform administrators) -- fixed English, never the translated dashboard sentence.
    private const FAILURE_REASONS = [
        self::NOT_ELIGIBLE => 'Not sent: the organisation is no longer a verified provider.',
        self::BILLING_SUSPENDED => "Not sent: the organisation's billing is suspended.",
        self::NO_ACCOUNT => 'Not sent: the organisation has no payout account.',
        self::ACCOUNT_NOT_APPROVED => 'Not sent: the payout account is not approved.',
        self::ACCOUNT_WAITING => 'Not sent: the payout account is still inside its wait after approval.',
    ];

    public static function failureReason(string $hold): string
    {
        return self::FAILURE_REASONS[$hold] ?? 'Not sent: payouts are on hold.';
    }

    // One clear sentence per hold for the people who see it (lang/en/organizations.php, payouts.holds.*).
    public static function message(string $hold): string
    {
        return match ($hold) {
            self::NOT_ELIGIBLE => __('organizations.payouts.holds.not_eligible'),
            self::BILLING_SUSPENDED => __('organizations.payouts.holds.billing_suspended'),
            self::NO_ACCOUNT => __('organizations.payouts.holds.no_account'),
            self::ACCOUNT_NOT_APPROVED => __('organizations.payouts.holds.account_not_approved'),
            default => __('organizations.payouts.holds.account_waiting'),
        };
    }
}
