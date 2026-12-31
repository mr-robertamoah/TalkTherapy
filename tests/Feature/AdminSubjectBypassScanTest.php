<?php

// SCRUM-587 (ratchet): wherever the app acts on someone's care -- sessions, therapies, groups, discussions, topics,
// messages, attendance, video, requests, payments, counsellors, payouts, recognition, suspensions, the support inbox, the
// services and (non-admin) controllers behind them, and the care models' own rules -- an administrator's power goes
// through App\Support\AdminAuthority (over() / overCounsellor()), which leaves out an administrator who is a client (or
// guardian) there. A bare isAdmin() / isNotAdmin() / isSuperAdmin() call in these places is allowed only where listed
// below, with the reason; the count must match exactly, so fixing a site means shrinking its entry (and a new bare call
// fails until it is justified here). Comments don't count. isSuperAdmin() is counted too: a super-admin-only power over
// someone's care needs the same involvement check (a super administrator can be a client as well).

const ASBS_ACTION_DIRECTORIES = [
    'Session', 'Therapy', 'GroupTherapy', 'Payout', 'Counsellor', 'CounsellorVerification', 'Recognition', 'Suspension', 'Contact',
    'Message', 'TherapyTopic', 'Discussion', 'Request', 'Transaction', 'SessionAttendance', 'Video', 'VideoConsent',
];

const ASBS_MODELS = ['Therapy.php', 'GroupTherapy.php', 'Discussion.php'];

// path under app/ => [number of bare calls, why it stays (or the milestone that removes it)]
function asbsAllowlist(): array
{
    return [
        'Actions/Therapy/DeleteTherapyAction.php' => [1, 'only to log an involved administrator\'s ignored "delete the recordings now"; the power itself is AdminAuthority::over ($outsideAdmin)'],
        'Actions/Therapy/ResolveTherapyCardStateAction.php' => [1, 'which button a discovery card shows (view); no power over the therapy'],
        'Actions/Therapy/EnsureIsCounsellorAction.php' => [1, 'M3: review -- lets an administrator act where a counsellor profile is required'],
        'Actions/Counsellor/EnsureCanCreateCounsellorAction.php' => [1, 'making someone a counsellor: no care subject yet'],
        'Actions/Counsellor/EnsureUserCanSetCounsellorPricingAction.php' => [1, 'M3: AdminAuthority::overCounsellor'],
        'Actions/Counsellor/EnsureCanUpdateCounsellorAction.php' => [1, 'M3: AdminAuthority::overCounsellor'],
        'Actions/CounsellorVerification/EnsureCanRevokeCounsellorVerificationAction.php' => [3, 'M3: AdminAuthority::overCounsellor (the two isSuperAdmin() calls keep a super administrator\'s verification out of a normal admin\'s reach)'],
        'Actions/CounsellorVerification/SendCounsellorVerificationRemindersAction.php' => [1, 'M3: AdminAuthority::overCounsellor (who approves a renewal)'],
        'Actions/Payout/GetPayoutTargetCounsellorAction.php' => [1, 'M3: AdminAuthority::overCounsellor'],
        'Actions/Counsellor/EnsureCanDeleteCounsellorAction.php' => [1, 'M3: AdminAuthority::overCounsellor (super administrators only)'],
        'Actions/Message/EnsureUserCanAccessTherapyContentAction.php' => [1, 'a help chat\'s admin read, decided by HelpRequest::involvesAdmin (the help request\'s own involvement rule)'],
        'Actions/Request/EnsureCanManageRefundRequestsAction.php' => [1, 'M3: refund list masks the admin\'s own and their care\'s refunds'],
        'Actions/Request/EnsureUserCanRespondToRequestAction.php' => [1, 'M3: adminMayAnswer refuses requests from AdminInvolvement::people() and refunds not over() the payment\'s therapy'],
        'Actions/Suspension/EnsureCanApplySuspensionAction.php' => [2, 'super administrators only; involvement checked by Report::involves (EnsureAdminCanReviewReportAction) -- and a super administrator can\'t be suspended (a rule about the target, not the actor)'],
        'Actions/Suspension/EnsureCanManageSuspensionAction.php' => [1, 'super administrators only; involvement checked by Suspension::involves right after'],
        'Services/AdminAccountSetupService.php' => [1, 'whether the revoker is still an administrator, to tell them -- a notice, no power'],
        'Services/CounsellorRecognitionService.php' => [1, 'M3: viewing the recognition page (overCounsellor per counsellor)'],
        'Services/CounsellorService.php' => [4, 'M3: two record who verified (addedby), two gate the admin counsellor list and stats (overCounsellor per counsellor)'],
        'Services/PlatformFeeWaiverService.php' => [1, 'platform-wide fee waivers linked to a recognition month: no care subject'],
        'Services/ReportService.php' => [1, 'which reports a list shows; each report\'s involvement is Report::involves'],
        'Services/RequestService.php' => [1, 'M3: requests an admin may answer, listed (refunds and their own care masked)'],
        'Services/UserService.php' => [1, 'the admin users list; involved rows marked by AdminInvolvement (SCRUM-555)'],
        'Actions/Contact/ReplyToContactAction.php' => [1, 'M3: support messages about their own care'],
        'Actions/Contact/TransitionContactStatusAction.php' => [1, 'M3: support messages about their own care'],
    ];
}

// Bare isAdmin()/isNotAdmin() method calls in a PHP file, comments and strings ignored.
function asbsCount(string $path): int
{
    $tokens = array_values(array_filter(
        token_get_all(file_get_contents($path)),
        fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));

    $count = 0;
    foreach ($tokens as $i => $token) {
        if (is_array($token) && $token[0] === T_STRING && in_array($token[1], ['isAdmin', 'isNotAdmin', 'isSuperAdmin'], true)
            && isset($tokens[$i - 1], $tokens[$i + 1])
            && is_array($tokens[$i - 1]) && in_array($tokens[$i - 1][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && $tokens[$i + 1] === '(') {
            $count++;
        }
    }

    return $count;
}

/** @return array<int, string> every scanned PHP file */
function asbsFiles(): array
{
    $files = [];
    $walk = function (string $root) use (&$files) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    };

    foreach (ASBS_ACTION_DIRECTORIES as $directory) {
        $walk(app_path("Actions/{$directory}"));
    }
    $walk(app_path('Services'));
    // Controllers outside the admin area (Admin*Controller, AdministratorController sit behind the admin middleware).
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http/Controllers'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && ! str_starts_with($file->getFilename(), 'Admin')) {
            $files[] = $file->getPathname();
        }
    }
    foreach (ASBS_MODELS as $model) {
        $files[] = app_path("Models/{$model}");
    }

    return $files;
}

/** @return array<string, int> path under app/ => count, files with at least one */
function asbsFound(): array
{
    $found = [];
    foreach (asbsFiles() as $path) {
        if (($count = asbsCount($path)) > 0) {
            $found[str_replace(app_path().'/', '', $path)] = $count;
        }
    }
    ksort($found);

    return $found;
}

it('scans only folders that exist', function () {
    foreach (ASBS_ACTION_DIRECTORIES as $directory) {
        expect(app_path("Actions/{$directory}"))->toBeDirectory();
    }
    foreach (ASBS_MODELS as $model) {
        expect(app_path("Models/{$model}"))->toBeFile();
    }
});

it('allows a bare isAdmin() in a care action only where listed, with a reason, and the count exact', function () {
    $allowed = collect(asbsAllowlist())->map(fn (array $entry) => $entry[0])->sortKeys()->all();

    foreach (asbsAllowlist() as $path => [, $reason]) {
        expect($reason)->not->toBeEmpty($path);
    }

    expect(asbsFound())->toBe($allowed, 'A bare isAdmin()/isNotAdmin()/isSuperAdmin() where care is acted on: use AdminAuthority::over()/overCounsellor(), or list it in AdminSubjectBypassScanTest with the reason. A fixed site: shrink its entry.');
});
