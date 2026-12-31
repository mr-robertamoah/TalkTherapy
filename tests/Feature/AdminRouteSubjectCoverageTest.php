<?php

use Illuminate\Routing\Route;

// SCRUM-587 (ratchet): an administrator can also be a client, so every admin route either has no care subject (global),
// or checks that the administrator isn't involved in the subject it acts on -- a therapy, group, session, a counsellor
// caring for them, a report or flag about their care -- and has a test proving it. A new admin route fails here until it
// is classified. 'pending-M3' marks a route whose guard lands later in this branch; ARRT_ALLOW_PENDING flips to false
// when that milestone is done, and from then on a pending entry fails the test too.

const ARRT_ALLOW_PENDING = false; // SCRUM-587 M3 done: every admin route is global or covered.

// route name => ['global', why it has no care subject]
//             | ['covered', the test file, a piece of the name of the test in it that proves an involved administrator is
//                refused / not shown it]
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
        'administrator.reports' => ['covered', 'tests/Feature/AdminReportReviewTest.php', 'the JSON report list shows an admin a report they are part of only as existing'],
        'administrator.reports.show' => ['covered', 'tests/Feature/AdminReportReviewTest.php', 'an admin who is part of the report cannot review it'],
        'admin.reports.status' => ['covered', 'tests/Feature/AdminReportReviewTest.php', 'an admin who is part of the report cannot review it'],
        'admin.reports.party' => ['covered', 'tests/Feature/AdminReportReviewTest.php', 'an admin who is part of the report cannot review it'],
        'admin.reports.help_requester' => ['covered', 'tests/Feature/HelpReportTest.php', 'an involved admin sees only that it exists'],
        'admin.reports.recordings.play' => ['covered', 'tests/Feature/AdminReportReviewTest.php', 'a guardian of the reporter, the reported person or the therapy client is part of the report'],
        'admin.reports.conversation' => ['covered', 'tests/Feature/AdminReportReviewTest.php', 'a guardian of the reporter, the reported person or the therapy client is part of the report'],
        'admin.reports.attachments.show' => ['covered', 'tests/Feature/AdminReportReviewTest.php', 'a guardian of the reporter, the reported person or the therapy client is part of the report'],
        'admin.suspensions.apply' => ['covered', 'tests/Feature/SuspensionTest.php', 'only an uninvolved super admin can suspend'],
        'administrator.suspensions' => ['covered', 'tests/Feature/SuspensionTest.php', 'an involved admin sees only that it exists'],
        'admin.suspensions.appeal' => ['covered', 'tests/Feature/SuspensionTest.php', 'treated as involved even after the report is re-pointed'],
        'admin.suspensions.lift' => ['covered', 'tests/Feature/SuspensionTest.php', 'treated as involved even after the report is re-pointed'],
        'administrator.safety_flags' => ['covered', 'tests/Feature/AdminListPagingSafetyTest.php', 'a closed safety alert the viewer is involved in is neither listed nor counted'],
        'admin.safety_flags.list' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'leaves out involved ones'],
        'admin.safety_flags.acknowledge' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'administrators who are a former member, one of its counsellors, or a guardian of another member are involved'],
        'admin.safety_flags.action' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'administrators who are a former member, one of its counsellors, or a guardian of another member are involved'],
        'admin.safety_flags.note' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'administrators who are a former member, one of its counsellors, or a guardian of another member are involved'],
        'admin.safety_flags.notice' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'administrators who are a former member, one of its counsellors, or a guardian of another member are involved'],
        'admin.safety_flags.reason' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'administrators who are a former member, one of its counsellors, or a guardian of another member are involved'],
        'admin.safety_flags.reassign' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'to another uninvolved administrator'],
        'admin.safety_flags.resolve' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'administrators who are a former member, one of its counsellors, or a guardian of another member are involved'],
        'admin.safety_flags.who' => ['covered', 'tests/Feature/SafetyFlagTest.php', 'administrators who are a former member, one of its counsellors, or a guardian of another member are involved'],
        'administrator.help_requests' => ['covered', 'tests/Feature/HelpAdminQueueTest.php', 'an involved administrator sees and does nothing'],
        'admin.help_requests.queue' => ['covered', 'tests/Feature/HelpAdminQueueTest.php', 'an involved administrator sees and does nothing'],
        'admin.help_requests.close' => ['covered', 'tests/Feature/HelpAdminQueueTest.php', 'an involved administrator sees and does nothing'],
        'admin.help_requests.counsellors' => ['covered', 'tests/Feature/HelpAdminQueueTest.php', 'an involved administrator sees and does nothing'],
        'admin.help_requests.invite' => ['covered', 'tests/Feature/HelpAdminQueueTest.php', 'an involved administrator sees and does nothing'],
        'admin.help_requests.reveal' => ['covered', 'tests/Feature/HelpAdminQueueTest.php', 'an involved administrator sees and does nothing'],
        'admin.help_requests.ring' => ['covered', 'tests/Feature/HelpAdminQueueTest.php', 'an involved administrator sees and does nothing'],
        'administrator.safeguarding_exceptions' => ['covered', 'tests/Feature/SafeguardingExceptionTest.php', 'an administrator involved with the minor sees summaries'],
        'admin.safeguarding_exceptions.grant' => ['covered', 'tests/Feature/SafeguardingExceptionTest.php', 'a super administrator who co-counsels the minor can\'t answer the request'],
        'admin.safeguarding_exceptions.end' => ['covered', 'tests/Feature/SafeguardingExceptionTest.php', 'a super administrator who co-counsels the minor can\'t answer the request'],
        'administrator.requests' => ['covered', 'tests/Feature/AdminRequestQueueTest.php', 'an admin\'s own age verification is listed with no buttons'],
        'administrator.therapies' => ['covered', 'tests/Feature/AdminTherapiesPageTest.php', 'the page shows an administrator the therapies they take part in as such'],
        'administrator.users' => ['covered', 'tests/Feature/AdminUserRowsTest.php', 'an administrator involved in a suspension isn\'t told the account is suspended'],
        'administrator.guardianships' => ['global', 'read-only list of guardianship links; no action on anyone\'s care'],
        'admin.account_setup.guardianships.store' => ['covered', 'tests/Feature/AdminAccountSetup/LinkGuardianTest.php', 'the guardian is the administrator'],

        // SCRUM-558 (M5): sessions whose end waits for an administrator.
        'administrator.session_end_reviews' => ['covered', 'tests/Feature/SessionEnds/SessionEndReviewQueueTest.php', 'the queue leaves out sessions the viewer is involved in'],
        'administrator.session_end_reviews.show' => ['covered', 'tests/Feature/SessionEnds/SessionEndReviewQueueTest.php', 'an involved administrator gets not found'],
        'administrator.session_end_reviews.decide' => ['covered', 'tests/Feature/SessionEnds/SessionEndReviewQueueTest.php', 'an involved administrator gets not found'],
        // SCRUM-587 (M3): counsellors, money, the support inbox, badges and organisations.
        'admin.badges' => ['covered', 'tests/Feature/AdminAsClient/RequestsAndRefundsTest.php', 'and the badges route says so'],
        'administrator.counsellors' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'the admin lists mark that counsellor involved'],
        'admin.counsellors' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'the admin lists mark that counsellor involved'],
        'admin.counsellors.delete' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'pricing, payouts, their profile and deleting it'],
        'admin.counsellors.stats' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'statistics and verification history are not theirs to see'],
        'admin.counsellors.verification.events' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'statistics and verification history are not theirs to see'],
        'admin.counsellors.verification.revoke' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'verification: no answering their verification request, revoking it'],
        'administrator.counsellor_verification' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'verification: no answering their verification request, revoking it'],
        'admin.account_setup.counsellors.verify' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'verification: no answering their verification request, revoking it'],
        'admin.counsellors.fee-waivers.index' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'admin.counsellors.fee-waivers.store' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'admin.counsellors.fee-waivers.delete' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'admin.counsellors.fee-waivers.end' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'administrator.recognition' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'admin.recognition.add' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'admin.recognition.approve' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'admin.recognition.skip' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'admin.recognition.counsellors' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'admin.recognition.suggestions' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'recognition and fee waivers: never deciding on their own counsellor'],
        'administrator.payouts' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'payout overview is not theirs to see'],
        'admin.payouts.counsellor-overview' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'payout overview is not theirs to see'],
        'administrator.refund_requests' => ['covered', 'tests/Feature/AdminAsClient/RequestsAndRefundsTest.php', 'the refund list shows an involved refund only as involved'],
        'admin.users.update' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'their counsellor\'s account: no edit, delete or two-factor reset'],
        'admin.users.delete' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'their counsellor\'s account: no edit, delete or two-factor reset'],
        'admin.users.two_factor.reset' => ['covered', 'tests/Feature/AdminAsClient/CounsellorGuardsTest.php', 'their counsellor\'s account: no edit, delete or two-factor reset'],
        'admin.users.two_factor.reset.cancel' => ['global', 'only stops a scheduled two-factor reset: it makes an account safer, never acts on anyone\'s care'],
        'administrator.support_messages' => ['covered', 'tests/Feature/AdminAsClient/SupportInboxTest.php', 'the inbox shows it only as involved'],
        'administrator.support_messages.show' => ['covered', 'tests/Feature/AdminAsClient/SupportInboxTest.php', 'can\'t reply to it, change its status or open it'],
        'administrator.support_messages.reply' => ['covered', 'tests/Feature/AdminAsClient/SupportInboxTest.php', 'can\'t reply to it, change its status or open it'],
        'administrator.support_messages.transition' => ['covered', 'tests/Feature/AdminAsClient/SupportInboxTest.php', 'can\'t reply to it, change its status or open it'],
        'admin.help_requests.ring_counsellor' => ['covered', 'tests/Feature/AdminAsClient/SecurityFindingsTest.php', 'never ringing their own counsellor for someone else'],
        'administrator.organization_billing' => ['global', 'read-only list of organisations needing billing attention; acting on one is refuseIfOwnOrganization'],
        'admin.organization_invoices.retry_settlement' => ['covered', 'tests/Feature/AdminAsClient/SecurityFindingsTest.php', 'never acting on an organisation they belong to or run'],
        'admin.organization_payout_accounts.review' => ['covered', 'tests/Feature/AdminAsClient/SecurityFindingsTest.php', 'never acting on an organisation they belong to or run'],
        'administrator.organizations' => ['global', 'read-only list of organisations: an organisation is not anyone\'s care'],
        'administrator.organizations.show' => ['global', 'read-only page of an organisation (its legal details and admins): not anyone\'s care'],
        'admin.organizations.lift_billing_suspension' => ['covered', 'tests/Feature/AdminAsClient/SecurityFindingsTest.php', 'never acting on an organisation they belong to or run'],
        'admin.organization_payouts.store' => ['covered', 'tests/Feature/AdminAsClient/SecurityFindingsTest.php', 'never acting on an organisation they belong to or run'],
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

it('names a real test, in a real file, for every covered route, and a reason for every other one', function () {
    foreach (arrtClassification() as $key => $entry) {
        [$kind, $detail] = $entry;
        expect($kind)->toBeIn(['global', 'covered', 'pending-M3'], $key);
        expect($detail)->not->toBeEmpty($key);

        if ($kind === 'covered') {
            expect(base_path($detail))->toBeFile("{$key}: {$detail}");
            $test = $entry[2] ?? '';
            expect($test)->not->toBeEmpty("{$key}: name the covering test");
            // The name as written in the file (an apostrophe is escaped there).
            expect(str_contains(file_get_contents(base_path($detail)), str_replace("'", "\\'", $test)))->toBeTrue("{$key}: no test named like '{$test}' in {$detail}");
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
