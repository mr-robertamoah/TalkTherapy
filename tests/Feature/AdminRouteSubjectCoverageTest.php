<?php

use Illuminate\Routing\Route;

// SCRUM-587 (ratchet): an administrator can also be a client, so every admin route either has no care subject (global),
// or checks that the administrator isn't involved in the subject it acts on -- a therapy, group, session, a counsellor
// caring for them, a report or flag about their care -- and has a test proving it. A new admin route fails here until it
// is classified. 'pending-M3' marks a route whose guard lands later in this branch; ARRT_ALLOW_PENDING flips to false
// when that milestone is done, and from then on a pending entry fails the test too.

const ARRT_ALLOW_PENDING = true; // TODO(SCRUM-587 M3): set to false once every pending-M3 route below is guarded.

// route name => ['global', why it has no care subject]
//             | ['covered', the test file proving an involved administrator is refused / not shown it]
//             | ['pending-M3', what still needs a guard]
function arrtClassification(): array
{
    return [
        // Dashboard, settings and content that isn't anyone's care.
        'administrator' => ['global', 'the admin dashboard shell'],
        'administrator.platform_settings' => ['global', 'platform settings page'],
        'admin.settings.minimum-payout.update' => ['global', 'platform-wide setting'],
        'admin.settings.platform-fee.update' => ['global', 'platform-wide setting'],
        'admin.settings.platform-fee-waivers.store' => ['global', 'platform-wide fee waiver (no counsellor)'],
        'admin.settings.platform-fee-waivers.events' => ['global', 'platform-wide fee waiver history'],
        'admin.settings.platform-fee-waivers.delete' => ['global', 'platform-wide fee waiver'],
        'admin.settings.platform-fee-waivers.end' => ['global', 'platform-wide fee waiver'],
        'admin.settings.recognition-caps.update' => ['global', 'platform-wide setting'],
        'administrator.emergency_numbers' => ['global', 'emergency numbers directory'],
        'admin.emergency_numbers.store' => ['global', 'emergency numbers directory'],
        'admin.emergency_numbers.update' => ['global', 'emergency numbers directory'],
        'admin.emergency_numbers.delete' => ['global', 'emergency numbers directory'],
        'administrator.how_tos' => ['global', 'help articles'],
        'admin.how-tos.create' => ['global', 'help articles'],
        'admin.how-tos.update' => ['global', 'help articles'],
        'admin.how-tos.delete' => ['global', 'help articles'],
        'administrator.testimonials' => ['global', 'public testimonials'],
        'administrator.content-accesses' => ['global', 'audit log of admin reads (read-only)'],
        'administrator.account_setup_log' => ['global', 'audit log of account setup (read-only)'],
        'admin.account_setup.people' => ['global', 'people picker for account setup'],
        'admin.account_setup.users.store' => ['global', 'creates a new account'],
        'admin.account_setup.invites.resend' => ['global', 'resends an invite to an account the admin set up'],
        'admin.account_setup.counsellors.store' => ['global', 'creates a new counsellor account'],

        // Subjects already checked for involvement (Report::involves, SafetyFlag::involvesAdmin, Suspension::involves,
        // HelpRequest::involvesAdmin, TherapyTrait::involvesInOversight, AdminInvolvement / AdminSearch::withoutInvolved).
        'administrator.reports' => ['covered', 'tests/Feature/AdminListPagingReviewTest.php'],
        'administrator.reports.show' => ['covered', 'tests/Feature/AdminReportReviewTest.php'],
        'admin.reports.status' => ['covered', 'tests/Feature/AdminReportReviewTest.php'],
        'admin.reports.party' => ['covered', 'tests/Feature/AdminReportReviewTest.php'],
        'admin.reports.help_requester' => ['covered', 'tests/Feature/HelpReportTest.php'],
        'admin.reports.recordings.play' => ['covered', 'tests/Feature/AdminReportReviewTest.php'],
        'admin.reports.conversation' => ['covered', 'tests/Feature/AdminReportReviewTest.php'],
        'admin.reports.attachments.show' => ['covered', 'tests/Feature/AdminReportReviewTest.php'],
        'admin.suspensions.apply' => ['covered', 'tests/Feature/SuspensionTest.php'],
        'administrator.suspensions' => ['covered', 'tests/Feature/SuspensionTest.php'],
        'admin.suspensions.appeal' => ['covered', 'tests/Feature/SuspensionTest.php'],
        'admin.suspensions.lift' => ['covered', 'tests/Feature/SuspensionTest.php'],
        'administrator.safety_flags' => ['covered', 'tests/Feature/AdminListPagingSafetyTest.php'],
        'admin.safety_flags.list' => ['covered', 'tests/Feature/AdminListPagingSafetyTest.php'],
        'admin.safety_flags.acknowledge' => ['covered', 'tests/Feature/SafetyFlagHandlingTest.php'],
        'admin.safety_flags.action' => ['covered', 'tests/Feature/SafetyFlagHandlingTest.php'],
        'admin.safety_flags.note' => ['covered', 'tests/Feature/SafetyFlagHandlingTest.php'],
        'admin.safety_flags.notice' => ['covered', 'tests/Feature/SafetyFlagHandlingTest.php'],
        'admin.safety_flags.reason' => ['covered', 'tests/Feature/SafetyFlagHandlingTest.php'],
        'admin.safety_flags.reassign' => ['covered', 'tests/Feature/SafetyFlagHandlingTest.php'],
        'admin.safety_flags.resolve' => ['covered', 'tests/Feature/SafetyFlagHandlingTest.php'],
        'admin.safety_flags.who' => ['covered', 'tests/Feature/SafetyFlagHandlingTest.php'],
        'administrator.help_requests' => ['covered', 'tests/Feature/HelpAdminQueueTest.php'],
        'admin.help_requests.queue' => ['covered', 'tests/Feature/HelpAdminQueueTest.php'],
        'admin.help_requests.close' => ['covered', 'tests/Feature/HelpAdminQueueTest.php'],
        'admin.help_requests.counsellors' => ['covered', 'tests/Feature/HelpAdminQueueTest.php'],
        'admin.help_requests.invite' => ['covered', 'tests/Feature/HelpAdminQueueTest.php'],
        'admin.help_requests.reveal' => ['covered', 'tests/Feature/HelpAdminQueueTest.php'],
        'admin.help_requests.ring' => ['covered', 'tests/Feature/HelpAdminQueueTest.php'],
        'administrator.safeguarding_exceptions' => ['covered', 'tests/Feature/SafeguardingExceptionTest.php'],
        'admin.safeguarding_exceptions.grant' => ['covered', 'tests/Feature/SafeguardingExceptionTest.php'],
        'admin.safeguarding_exceptions.end' => ['covered', 'tests/Feature/SafeguardingExceptionTest.php'],
        'administrator.requests' => ['covered', 'tests/Feature/AdminRequestQueueTest.php'],
        'administrator.therapies' => ['covered', 'tests/Feature/AdminTherapiesPageTest.php'],
        'administrator.users' => ['covered', 'tests/Feature/AdminUserRowsTest.php'],
        'administrator.guardianships' => ['global', 'read-only list of guardianship links; no action on anyone\'s care'],
        'admin.account_setup.guardianships.store' => ['covered', 'tests/Feature/AdminAccountSetup/LinkGuardianTest.php'],

        // Counsellors, money, the support inbox and badges: guarded in M3 (AdminAuthority::overCounsellor and friends).
        'admin.badges' => ['pending-M3', 'counts must leave out what this admin may not act on'],
        'administrator.counsellors' => ['pending-M3', 'care counsellors shown as involved rows'],
        'admin.counsellors' => ['pending-M3', 'care counsellors shown as involved rows'],
        'admin.counsellors.delete' => ['pending-M3', 'overCounsellor'],
        'admin.counsellors.stats' => ['pending-M3', 'overCounsellor'],
        'admin.counsellors.verification.events' => ['pending-M3', 'overCounsellor'],
        'admin.counsellors.verification.revoke' => ['pending-M3', 'overCounsellor'],
        'administrator.counsellor_verification' => ['pending-M3', 'overCounsellor on answering a verification request'],
        'admin.account_setup.counsellors.verify' => ['pending-M3', 'overCounsellor'],
        'admin.counsellors.fee-waivers.index' => ['pending-M3', 'overCounsellor'],
        'admin.counsellors.fee-waivers.store' => ['pending-M3', 'overCounsellor'],
        'admin.counsellors.fee-waivers.delete' => ['pending-M3', 'overCounsellor'],
        'admin.counsellors.fee-waivers.end' => ['pending-M3', 'overCounsellor'],
        'administrator.recognition' => ['pending-M3', 'overCounsellor'],
        'admin.recognition.add' => ['pending-M3', 'overCounsellor'],
        'admin.recognition.approve' => ['pending-M3', 'overCounsellor'],
        'admin.recognition.skip' => ['pending-M3', 'overCounsellor'],
        'admin.recognition.counsellors' => ['pending-M3', 'overCounsellor'],
        'admin.recognition.suggestions' => ['pending-M3', 'overCounsellor'],
        'administrator.payouts' => ['pending-M3', 'overCounsellor on payout targets'],
        'admin.payouts.counsellor-overview' => ['pending-M3', 'overCounsellor (GetPayoutTargetCounsellorAction)'],
        'administrator.refund_requests' => ['pending-M3', 'mask the admin\'s own refund requests'],
        'admin.users.update' => ['pending-M3', 'their care counsellor\'s account (EnsureCanUpdateUserByAdminAction)'],
        'admin.users.delete' => ['pending-M3', 'their care counsellor\'s account'],
        'admin.users.two_factor.reset' => ['pending-M3', 'their care counsellor\'s account (ResetTwoFactorByAdminAction)'],
        'admin.users.two_factor.reset.cancel' => ['pending-M3', 'their care counsellor\'s account'],
        'administrator.support_messages' => ['pending-M3', 'messages about their care, or their own'],
        'administrator.support_messages.show' => ['pending-M3', 'messages about their care, or their own'],
        'administrator.support_messages.reply' => ['pending-M3', 'ReplyToContactAction'],
        'administrator.support_messages.transition' => ['pending-M3', 'TransitionContactStatusAction'],
        'admin.help_requests.ring_counsellor' => ['pending-M3', 'ringing a counsellor caring for them'],
        'administrator.organization_billing' => ['pending-M3', 'decide: an organisation is not care; their own organisation\'s bill?'],
        'admin.organization_invoices.retry_settlement' => ['pending-M3', 'decide: their own organisation\'s bill?'],
        'admin.organization_payout_accounts.review' => ['pending-M3', 'decide: their own organisation?'],
        'administrator.organizations' => ['pending-M3', 'decide: their own organisation?'],
        'administrator.organizations.show' => ['pending-M3', 'decide: their own organisation?'],
        'admin.organizations.lift_billing_suspension' => ['pending-M3', 'decide: their own organisation?'],
        'admin.organization_payouts.store' => ['pending-M3', 'decide: their own organisation?'],
    ];
}

function arrtKeyOf(Route $route): string
{
    return $route->getName() ?? implode('|', $route->methods()).' '.$route->uri();
}

/** @return array<string, Route> */
function arrtAdminRoutes(): array
{
    $routes = [];
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $uri = $route->uri();
        $admin = in_array('admin', $route->gatherMiddleware(), true)
            || str_starts_with($uri, 'administrator')
            || str_starts_with($uri, 'api/administrator')
            || str_starts_with($uri, 'api/admin/');

        if ($admin) {
            $routes[arrtKeyOf($route)] = $route;
        }
    }

    return $routes;
}

it('classifies every admin route by whether it acts on someone\'s care', function () {
    $unclassified = array_diff(array_keys(arrtAdminRoutes()), array_keys(arrtClassification()));

    expect($unclassified)->toBe([], 'Classify these admin routes in AdminRouteSubjectCoverageTest (global, covered by a test, or pending): '.implode(', ', $unclassified));
});

it('keeps no classification for a route that no longer exists', function () {
    $stale = array_diff(array_keys(arrtClassification()), array_keys(arrtAdminRoutes()));

    expect(array_values($stale))->toBe([]);
});

it('names a real test file for every covered route, and a reason for every global one', function () {
    foreach (arrtClassification() as $key => [$kind, $detail]) {
        expect($kind)->toBeIn(['global', 'covered', 'pending-M3'], $key);
        expect($detail)->not->toBeEmpty($key);

        if ($kind === 'covered') {
            expect(base_path($detail))->toBeFile("{$key}: {$detail}");
        }
    }
});

it('leaves no admin route pending once its milestone is done', function () {
    $pending = array_keys(array_filter(arrtClassification(), fn (array $entry) => $entry[0] === 'pending-M3'));

    if (ARRT_ALLOW_PENDING) {
        expect($pending)->not->toBeEmpty('Nothing is pending: set ARRT_ALLOW_PENDING to false.');

        return;
    }

    expect($pending)->toBe([]);
});
