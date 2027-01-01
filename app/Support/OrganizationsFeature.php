<?php

namespace App\Support;

use App\Enums\LinkTypeEnum;
use App\Enums\RequestTypeEnum;
use App\Notifications;
use Illuminate\Support\Facades\Log;

// SCRUM-600: the one answer to "are organisations on, on this server?" (ORGANIZATIONS_ENABLED, config/organization.php,
// off when unset). Every organisation route carries the `organizations` middleware (a 404 while off,
// EnsureOrganizationsAreEnabled); the actions, resources and shared props ask here, never the config directly.
//
// While off (the user's decisions, 2027-01-01): nothing is deleted. Members covered by an organisation pay as
// individuals from their next session or payment (the coverage and "pay through my organisation" paths answer "no
// organisation"). Open organisation invoices are paused, not cancelled: settlement and the other organisation scheduled
// jobs are logged no-ops (skipped()) -- except the lookup of organisation charges already in flight. No organisation
// notification is sent (SuppressOrganizationNotifications) or listed (NotificationCenter), except those about money
// already moved (SENT_EVEN_WHILE_OFF). Switching it back on resumes all of it.
final class OrganizationsFeature
{
    // The notifications about organisations not sent while the feature is off, and hidden from the notification
    // centre. OrganizationsFeatureOffTest keeps every App\Notifications\Organization* class in this list or in
    // SENT_EVEN_WHILE_OFF.
    public const NOTIFICATIONS = [
        Notifications\OrganizationBillingSuspensionMayBeResolvedNotification::class,
        Notifications\OrganizationContactEmailChangedNotification::class,
        Notifications\OrganizationCounsellorAffiliationEndedNotification::class,
        Notifications\OrganizationCounsellorCompensationChangeAcceptedNotification::class,
        Notifications\OrganizationCounsellorCompensationChangeExpiredNotification::class,
        Notifications\OrganizationCounsellorCompensationChangeExpiryReminderNotification::class,
        Notifications\OrganizationCounsellorCompensationChangeProposedNotification::class,
        Notifications\OrganizationCounsellorCompensationChangeRejectedNotification::class,
        Notifications\OrganizationIdentityChangedNotification::class,
        Notifications\OrganizationMemberJoinedGuardianNotification::class,
        Notifications\OrganizationMembershipEndedNotification::class,
        Notifications\OrganizationPayoutAccountAwaitingReviewNotification::class,
        Notifications\OrganizationPayoutAccountChangedForFormerContactNotification::class,
        Notifications\OrganizationPayoutAccountChangedNotification::class,
        Notifications\OrganizationPayoutFailedAdminNotification::class,
        Notifications\OrganizationRosterChangedNotification::class,
        Notifications\OrganizationShareRefundedAfterPayoutNotification::class,
        Notifications\OrganizationVerificationRequestRejectedNotification::class,
    ];

    // SCRUM-600 (review): organisation notifications sent even while the feature is off -- each tells of money that has
    // already moved (an organisation-financed payment refunded, an organisation payout's outcome). Every
    // App\Notifications\Organization* class is in one of the two lists (OrganizationsFeatureOffTest).
    public const SENT_EVEN_WHILE_OFF = [
        Notifications\OrganizationFinancedTransactionRefundedNotification::class,
        // SCRUM-612: its counterpart, an automatic refund to the organisation that failed.
        Notifications\OrganizationFinancedRefundFailedNotification::class,
        Notifications\OrganizationPayoutStatusNotification::class,
    ];

    public static function enabled(): bool
    {
        return (bool) config('organization.enabled');
    }

    // PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED is a sub-flag: it applies only while organisations are on.
    public static function revenueShareEnabled(): bool
    {
        return self::enabled() && (bool) config('payments.organization_revenue_share.enabled');
    }

    /** @return array<int, string> the request types that belong to organisations (left out of every list while off) */
    public static function requestTypes(): array
    {
        return [
            RequestTypeEnum::organization->value,
            RequestTypeEnum::organizationCounsellorInvite->value,
            RequestTypeEnum::organizationCounsellorApplication->value,
            RequestTypeEnum::organizationMemberInvite->value,
            RequestTypeEnum::organizationMemberApplication->value,
            RequestTypeEnum::organizationCounsellorCompensationChange->value,
        ];
    }

    // A request or link type that can't be used while the feature is off.
    public static function hides(?string $requestOrLinkType): bool
    {
        return ! self::enabled() && (
            in_array($requestOrLinkType, self::requestTypes(), true)
            || $requestOrLinkType === LinkTypeEnum::organizationSelfApply->value
        );
    }

    // For a scheduled job or background action: true (and logged) when it must do nothing because the feature is off.
    // Its work waits -- an open invoice stays open -- and runs on the first run after the feature is switched back on.
    public static function skipped(string $job): bool
    {
        if (self::enabled()) {
            return false;
        }

        Log::info('Organisations are switched off on this server (ORGANIZATIONS_ENABLED) -- skipped.', ['job' => $job]);

        return true;
    }
}
