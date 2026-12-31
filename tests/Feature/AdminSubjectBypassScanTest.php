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
    'User', 'Link', 'License', 'AccountSetup', 'SafeguardingException',
];

// Whole folders under app/ (recursively), and app/Actions' own top-level files.
const ASBS_APP_DIRECTORIES = ['Services', 'Http/Requests', 'Http/Resources', 'Support'];

const ASBS_MODELS = ['Therapy.php', 'GroupTherapy.php', 'Discussion.php'];

// path under app/ => [number of bare calls, why it stays (or the milestone that removes it)]
function asbsAllowlist(): array
{
    return [
        'Actions/AccountSetup/EnsureCanSetUpCounsellorAction.php' => [1, 'an administrator\'s account is not set up as a counsellor here (a rule about the target)'],
        'Actions/AccountSetup/LinkGuardianDirectlyAction.php' => [2, 'an administrator is never linked as a guardian or a ward here (rules about the targets); the actor\'s own care is refused by AdminInvolvement::people'],
        'Actions/License/EnsureUserCanViewLicenseDocumentAction.php' => [1, 'an administrator\'s look at a licence, refused for a counsellor caring for them (caredForBy)'],
        'Actions/SafeguardingException/EnsureCanManageSafeguardingExceptionAction.php' => [4, 'super administrators only; involvement is counsels() -- counselling the minor or being their guardian'],
        'Actions/Contact/ReplyToContactAction.php' => [1, 'who may use the support inbox at all; Contact::involvesAdmin is checked right after'],
        'Actions/Contact/TransitionContactStatusAction.php' => [1, 'who may use the support inbox at all; Contact::involvesAdmin is checked right after'],
        'Actions/Counsellor/EnsureCanCreateCounsellorAction.php' => [1, 'making someone a counsellor: no care subject yet'],
        'Actions/Counsellor/EnsureCanDeleteCounsellorAction.php' => [1, 'super administrators only, after the counsellor themselves and AdminAuthority::refuseIfCaredForBy, with overCounsellor'],
        'Actions/CounsellorVerification/EnsureCanRevokeCounsellorVerificationAction.php' => [2, 'a super administrator\'s verification is only another super administrator\'s to revoke (the actor\'s involvement is refuseIfCaredForBy + overCounsellor)'],
        'Actions/CounsellorVerification/SendCounsellorVerificationRemindersAction.php' => [1, 'whether whoever approved a renewal is still an administrator, to remind them: a notice, no power'],
        'Actions/EnsureIsAdminAction.php' => [1, 'the generic role gate (is this an administrator at all)'],
        'Actions/EnsureIsSuperAdminAction.php' => [1, 'the generic role gate (is this a super administrator at all)'],
        'Actions/Message/EnsureUserCanAccessTherapyContentAction.php' => [1, 'a help chat\'s admin read, decided by HelpRequest::involvesAdmin (the help request\'s own involvement rule)'],
        'Actions/Request/EnsureCanManageRefundRequestsAction.php' => [1, 'who may open the refund list at all; its rows are masked by Request::involvesAdmin (RefundRequestResource, AdminRequestQueue::involvedIds)'],
        'Actions/Request/EnsureUserCanRespondToRequestAction.php' => [1, 'a request waiting on an administrator is answered by one only by adminMayAnswer (Request::involvesAdmin)'],
        'Actions/Suspension/EnsureCanApplySuspensionAction.php' => [2, 'super administrators only; involvement checked by Report::involves (EnsureAdminCanReviewReportAction) -- and a super administrator can\'t be suspended (a rule about the target, not the actor)'],
        'Actions/Suspension/EnsureCanManageSuspensionAction.php' => [1, 'super administrators only; involvement checked by Suspension::involves right after'],
        'Actions/Therapy/DeleteTherapyAction.php' => [1, 'only to log an involved administrator\'s ignored "delete the recordings now"; the power itself is AdminAuthority::over ($outsideAdmin)'],
        'Actions/User/EnsureCanUpdateUserByAdminAction.php' => [5, 'who may change an email, its verified tick or an administrator\'s account (role rules); involvement is AdminAuthority::mayActOnPerson in UserService'],
        'Actions/User/EnsureUserCanViewIdentityDocumentAction.php' => [1, 'an administrator only for a request not involving them (Request::involvesAdmin)'],
        'Actions/User/EnsureUserMeetsTherapyRequirementsAction.php' => [1, 'an administrator starting a group as its counsellor keeps the old date-of-birth exemption (asking for therapy themselves doesn\'t)'],
        'Http/Requests/AdminCreateUserRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/AdminLinkGuardianRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/AdminUpdateUserRequest.php' => [2, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/AdminVerifyCounsellorRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/DecideCounsellorRecognitionRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/ManageAccountSetupRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/ManagePlatformFeeWaiverRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/ReplyToContactRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/SearchPeopleForSetupRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/SearchRecognitionCounsellorsRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/UpdateRecognitionCapsRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/VerifyCounsellorRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Requests/ViewCounsellorRecognitionRequest.php' => [1, 'FormRequest authorize(): who may post an admin form at all (a role gate); the action behind it decides involvement'],
        'Http/Resources/AdminCounsellorPayoutResource.php' => [1, 'SCRUM-589: the involved mask (AdminAuthority::overCounsellor) only applies to an administrator viewing the payout history'],
        'Http/Resources/AdminCounsellorResource.php' => [1, 'the latest revocation, shown to super administrators (display); the row\'s actions follow viewerInvolved'],
        'Http/Resources/AdminFailedRefundResource.php' => [1, 'SCRUM-589: the involved mask (Refund::involvesAdmin) only applies to an administrator viewing the failed refunds'],
        'Http/Resources/AdminPlatformFeeWaiverResource.php' => [1, 'platform-wide waivers\' manage buttons for super administrators: no care subject'],
        'Http/Resources/AdminRecognitionFeeWaiverResource.php' => [1, 'what a super administrator sees of a recognition waiver (display); acting on it goes through PlatformFeeWaiverService (refuseIfCaredForBy)'],
        'Http/Resources/AdminReportResource.php' => [4, 'super-administrator-only parts of a report an admin may review (Report::involves already decided that)'],
        'Http/Resources/AdminSafeguardingExceptionResource.php' => [1, 'super-administrator-only manage flag; involvement masked by EnsureCanManageSafeguardingExceptionAction'],
        'Http/Resources/AdminSuspensionResource.php' => [1, 'super-administrator-only parts; involvement masked by Suspension::involves above'],
        'Http/Resources/AdminUserResource.php' => [7, 'super-administrator-only account details on the admin users list (display); acting on an account is AdminAuthority::mayActOnPerson'],
        'Http/Resources/CounsellorRecognitionResource.php' => [2, 'stars and rank, shown to super administrators (display)'],
        'Http/Resources/CounsellorResource.php' => [1, 'a counsellor\'s contact details, shown to administrators (display): no power over anyone\'s care'],
        'Http/Resources/PostResource.php' => [1, 'whether a post is from an administrator (a label about the author)'],
        'Http/Resources/RefundRequestResource.php' => [2, 'the involved mask (Request::involvesAdmin) and the internal approval note for administrators'],
        'Http/Resources/ReportResource.php' => [2, 'the involved mask (Report::involves) and who a report names, unmasked only for an administrator it doesn\'t involve'],
        'Http/Resources/RequestResource.php' => [2, 'the admin queue\'s answered-by and safeguarding mask (role display); the involved mask is Request::masksForAdmin'],
        'Http/Resources/UserMiniResource.php' => [1, 'whether the viewer is an administrator, for what a person\'s card shows them (display)'],
        'Http/Resources/UserResource.php' => [3, 'the signed-in user\'s own role flags (about themselves)'],
        'Services/AdminAccountSetupService.php' => [1, 'whether the revoker is still an administrator, to tell them -- a notice, no power'],
        'Services/CounsellorRecognitionService.php' => [1, 'who may open the recognition page at all; each decision refuses a counsellor caring for them (refuseIfCaredForBy), their rows are redacted'],
        'Services/CounsellorService.php' => [1, 'who may list counsellors for the admin pages at all; each row says viewerInvolved, actions use refuseIfCaredForBy + overCounsellor'],
        'Services/GroupTherapyService.php' => [1, 'SCRUM-589: an administrator starting a group as its counsellor is not acting as a client, so the client guardian pause is skipped (EnsureUserMeetsTherapyRequirementsAction\'s exemption)'],
        'Services/PlatformFeeWaiverService.php' => [1, 'who may see the waivers linked to a recognition month at all (display); a counsellor\'s own waivers are refuseIfCaredForBy (findCounsellor)'],
        'Services/ReportService.php' => [1, 'which reports a list shows; each report\'s involvement is Report::involves'],
        'Services/RequestService.php' => [1, 'which requests a list shows an administrator; answering is adminMayAnswer (Request::involvesAdmin)'],
        'Services/UserService.php' => [1, 'the admin users list; involved rows marked by AdminInvolvement (SCRUM-555)'],
        'Support/AdminAuthority.php' => [7, 'the rule itself: every power first asks whether the user is an administrator'],
        'Support/AdminNavigation.php' => [2, 'which admin menu items show (role gates)'],
        'Support/AdminRequestQueue.php' => [2, 'which queue types a role sees (role gates)'],
        'Support/CounsellorVerification.php' => [1, 'the admin view of a verification, refused for a counsellor caring for them (caredForBy)'],
        'Support/NotificationCenter.php' => [2, 'which notification categories a role gets (role gates)'],
        'Support/TwoFactorRequirement.php' => [1, 'administrators must use two-factor sign-in (a role rule)'],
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
    foreach (ASBS_APP_DIRECTORIES as $directory) {
        $walk(app_path($directory));
    }
    foreach (glob(app_path('Actions/*.php')) as $file) {
        $files[] = $file;
    }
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
