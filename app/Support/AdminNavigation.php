<?php

namespace App\Support;

use App\Enums\RequestTypeEnum;
use App\Models\User;

// SCRUM-387: the admin area's sidebar, defined once and already filtered for the viewer's role.
// Shared with every admin page (HandleInertiaRequestsV2); AdminLayout.vue only renders it.
// Each item: `key`, `label`, `route` (its name), `match` (the route names it is current for, as
// route().current() takes them) and `countKey` (its badge in GetAdminToDoCountsAction::badges(),
// or null for none).
class AdminNavigation
{
    /** @return array<int, array{key: string, label: string, items: array<int, array>}> */
    public static function for(?User $user): array
    {
        if (! $user?->isAdmin()) {
            return [];
        }

        $isSuper = $user->isSuperAdmin();

        return [
            ['key' => 'overview', 'label' => 'Overview', 'items' => [
                self::item('overview', 'Overview', 'administrator'),
            ]],
            ['key' => 'people', 'label' => 'People', 'items' => array_values(array_filter([
                self::item('users', 'Users', 'administrator.users'),
                self::item('counsellors', 'Counsellors', 'administrator.counsellors'),
                // SCRUM-491: every therapy, to delete one.
                self::item('therapies', 'Therapies', 'administrator.therapies'),
                // SCRUM-577: every guardianship; a super administrator links a guardian from it.
                self::item('guardianships', 'Guardianships', 'administrator.guardianships'),
                self::item('counsellor-verification', 'Counsellor verification', 'administrator.counsellor_verification', AdminRequestQueue::countKey(RequestTypeEnum::counsellor->value)),
                // SCRUM-526: every organisation, and its page (where its verification is decided); the badge is the
                // organisations waiting to be verified. An organisation's page counts as Organisations.
                // SCRUM-600: only while organisations are switched on (OrganizationsFeature), as the billing item.
                OrganizationsFeature::enabled() ? self::item('organizations', 'Organisations', 'administrator.organizations', AdminRequestQueue::countKey(RequestTypeEnum::organization->value), 'administrator.organizations*') : null,
                // SCRUM-578: what super administrators did with the account-setup tools (super administrators only).
                $isSuper ? self::item('account-setup-log', 'Account setup log', 'administrator.account_setup_log') : null,
            ]))],
            ['key' => 'requests', 'label' => 'Requests to resolve', 'items' => [
                self::item('requests', 'Requests to resolve', 'administrator.requests', 'requests'),
                // SCRUM-580 (SCRUM-560 M2): "Contact us" messages (the badge is the open ones). A message's own page
                // counts as Support messages.
                self::item('support-messages', 'Support messages', 'administrator.support_messages', 'supportMessages', 'administrator.support_messages*'),
                // SCRUM-558 (M5): sessions whose end waits for an administrator (the badge is the open ones the viewer
                // may decide). A review's own page counts as this.
                self::item('session-end-reviews', 'Sessions awaiting a decision', 'administrator.session_end_reviews', 'sessionEndReviews', 'administrator.session_end_reviews*'),
            ]],
            ['key' => 'safety', 'label' => 'Safety', 'items' => array_values(array_filter([
                // SCRUM-33 (TT-4.4b): people waiting for urgent help (the badge is live).
                self::item('help-requests', 'Urgent help', 'administrator.help_requests', 'helpRequests'),
                // SCRUM-32: counsellors' safety flags (hidden until SAFETY_FLAGS_ENABLED; the badge is live).
                config('safety.enabled') ? self::item('safety-flags', 'Safety alerts', 'administrator.safety_flags', 'safetyAlerts') : null,
                // A report's own page counts as Reports.
                self::item('reports', 'Reports', 'administrator.reports', 'reports', 'administrator.reports*'),
                self::item('suspensions', 'Suspensions', 'administrator.suspensions', 'suspensionAppeals'),
                self::item('safeguarding-exceptions', 'Safeguarding exceptions', 'administrator.safeguarding_exceptions'),
                // SCRUM-33: what the "I need help now" dialog shows.
                self::item('emergency-numbers', 'Emergency numbers', 'administrator.emergency_numbers'),
                $isSuper ? self::item('read-log', 'Read log', 'administrator.content-accesses') : null,
            ]))],
            ['key' => 'money', 'label' => 'Money', 'items' => array_values(array_filter([
                self::item('payouts', 'Payouts', 'administrator.payouts', 'failedPayouts'),
                // SCRUM-527: the platform fee and minimum payouts (they were at the top of Payouts).
                self::item('platform-settings', 'Platform settings', 'administrator.platform_settings'),
                // TT-7.11d2/SCRUM-474: next to Payouts -- a recognition is where SCRUM-475's per-counsellor fee waiver
                // is given.
                self::item('recognition', 'Counsellor recognition', 'administrator.recognition'),
                // Pending refund requests and failed refunds: the page lists both.
                self::item('refund-requests', 'Refund requests', 'administrator.refund_requests', 'refunds'),
                OrganizationsFeature::enabled() ? self::item('organization-billing', 'Organisation billing', 'administrator.organization_billing', 'organizationBilling') : null,
            ]))],
            ['key' => 'content', 'label' => 'Content', 'items' => [
                self::item('testimonials', 'Testimonials', 'administrator.testimonials'),
                self::item('how-tos', 'How-tos', 'administrator.how_tos'),
            ]],
        ];
    }

    private static function item(string $key, string $label, string $route, ?string $countKey = null, ?string $match = null): array
    {
        return ['key' => $key, 'label' => $label, 'route' => $route, 'match' => $match ?? $route, 'countKey' => $countKey];
    }
}
