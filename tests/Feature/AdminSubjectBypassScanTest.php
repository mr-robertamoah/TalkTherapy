<?php

// SCRUM-587 (ratchet): in the actions that act on someone's care -- sessions, therapies, groups, counsellors, payouts,
// recognition, suspensions, the support inbox -- an administrator's power goes through App\Support\AdminAuthority
// (over() / overCounsellor()), which leaves out an administrator who is a client (or guardian) there. A bare isAdmin() /
// isNotAdmin() call in these folders is allowed only where listed below, with the reason; the count must match exactly,
// so fixing a site means shrinking its entry (and a new bare call fails until it is justified here). Comments don't count.

const ASBS_DIRECTORIES = ['Session', 'Therapy', 'GroupTherapy', 'Payout', 'Counsellor', 'CounsellorVerification', 'Recognition', 'Suspension', 'Contact'];

// path under app/Actions => [number of bare calls, why it stays (or the milestone that removes it)]
function asbsAllowlist(): array
{
    return [
        'Session/CreateSessionAction.php' => [1, 'M2: AdminAuthority::over'],
        'Session/EnsureCanChangeSessionTopicAction.php' => [1, 'M2: AdminAuthority::over'],
        'Session/EnsureCanCreateSessionAction.php' => [1, 'M2: AdminAuthority::over'],
        'Session/EnsureCanDeleteSessionAction.php' => [1, 'M2: AdminAuthority::over'],
        'Session/EnsureCanFailSessionAction.php' => [1, 'M2: AdminAuthority::over'],
        'Session/EnsureCanUpdateSessionAction.php' => [1, 'M2: AdminAuthority::over'],
        'Session/EnsureCanUpdateSessionStatusAction.php' => [1, 'M2: AdminAuthority::over'],
        'Session/EnsureConfirmedByAnotherPersonAction.php' => [3, 'M2: AdminAuthority::over (asker gone; who may confirm)'],
        'Session/EnsureSessionIsPastItsEndAction.php' => [1, 'M2: AdminAuthority::over'],
        'Therapy/DeleteTherapyAction.php' => [2, 'M2: AdminAuthority::over (already involvesInOversight by hand)'],
        'Therapy/EnsureCanEndTherapyAction.php' => [1, 'M2: AdminAuthority::over'],
        'Therapy/EnsureCanSetStrictPaymentGateAction.php' => [1, 'M2: AdminAuthority::over'],
        'Therapy/EnsureCanUpdateTherapyAction.php' => [1, 'M2: AdminAuthority::over'],
        'Therapy/EnsureNoSessionAwaitsItsEndAction.php' => [1, 'M2: AdminAuthority::over'],
        'GroupTherapy/EnsureCanSetGroupTherapyPaymentGateAction.php' => [1, 'M2: AdminAuthority::over'],
        'Therapy/EnsureUserHasAccessToTherapyAction.php' => [1, 'read access to a therapy page: an administrator\'s read of someone else\'s therapy is logged (RecordAdminContentReadAction); reading is not overseeing'],
        'Therapy/ResolveTherapyCardStateAction.php' => [1, 'which button a discovery card shows (view); no power over the therapy'],
        'Therapy/EnsureIsCounsellorAction.php' => [1, 'M3: review -- lets an administrator act where a counsellor profile is required'],
        'Counsellor/EnsureCanCreateCounsellorAction.php' => [1, 'making someone a counsellor: no care subject yet'],
        'Counsellor/EnsureUserCanSetCounsellorPricingAction.php' => [1, 'M3: AdminAuthority::overCounsellor'],
        'Counsellor/EnsureCanUpdateCounsellorAction.php' => [1, 'M3: AdminAuthority::overCounsellor'],
        'CounsellorVerification/EnsureCanRevokeCounsellorVerificationAction.php' => [1, 'M3: AdminAuthority::overCounsellor'],
        'CounsellorVerification/SendCounsellorVerificationRemindersAction.php' => [1, 'M3: AdminAuthority::overCounsellor (who approves a renewal)'],
        'Payout/GetPayoutTargetCounsellorAction.php' => [1, 'M3: AdminAuthority::overCounsellor'],
        'Contact/ReplyToContactAction.php' => [1, 'M3: support messages about their own care'],
        'Contact/TransitionContactStatusAction.php' => [1, 'M3: support messages about their own care'],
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
        if (is_array($token) && $token[0] === T_STRING && in_array($token[1], ['isAdmin', 'isNotAdmin'], true)
            && isset($tokens[$i - 1], $tokens[$i + 1])
            && is_array($tokens[$i - 1]) && in_array($tokens[$i - 1][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && $tokens[$i + 1] === '(') {
            $count++;
        }
    }

    return $count;
}

/** @return array<string, int> path under app/Actions => count, files with at least one */
function asbsFound(): array
{
    $found = [];
    foreach (ASBS_DIRECTORIES as $directory) {
        $root = app_path("Actions/{$directory}");
        if (! is_dir($root)) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && ($count = asbsCount($file->getPathname())) > 0) {
                $found[str_replace(app_path('Actions').'/', '', $file->getPathname())] = $count;
            }
        }
    }
    ksort($found);

    return $found;
}

it('scans only folders that exist', function () {
    foreach (ASBS_DIRECTORIES as $directory) {
        expect(app_path("Actions/{$directory}"))->toBeDirectory();
    }
});

it('allows a bare isAdmin() in a care action only where listed, with a reason, and the count exact', function () {
    $allowed = collect(asbsAllowlist())->map(fn (array $entry) => $entry[0])->sortKeys()->all();

    foreach (asbsAllowlist() as $path => [, $reason]) {
        expect($reason)->not->toBeEmpty($path);
    }

    expect(asbsFound())->toBe($allowed, 'A bare isAdmin()/isNotAdmin() in a care action: use AdminAuthority::over()/overCounsellor(), or list it in AdminSubjectBypassScanTest with the reason. A fixed site: shrink its entry.');
});
