<?php

use App\Actions\Cache\PruneExpiredDatabaseCacheAction;
use App\Actions\Contact\PruneContactMessagesAction;
use App\Actions\Counsellor\PurgeExpiredSoftDeletedCounsellorsAction;
use App\Actions\CounsellorVerification\RecordEndedCounsellorVerificationsAction;
use App\Actions\CounsellorVerification\SendCounsellorVerificationRemindersAction;
use App\Actions\Discussion\FailUnheldDiscussionsAction;
use App\Actions\Discussion\NotifyParticipantsOfStartingDiscussionsAction;
use App\Actions\GroupTherapy\FindUnallocatedGroupPaymentsAction;
use App\Actions\Guardianship\FindMinorsWithoutActiveGuardianAction;
use App\Actions\Guardianship\HandleGuardianLossAction;
use App\Actions\Guardianship\PruneGuardianPaymentAsksAction;
use App\Actions\Help\PruneHelpChatTranscriptsAction;
use App\Actions\Help\SweepHelpRequestsAction;
use App\Actions\Notification\PruneNotificationsAction;
use App\Actions\Organization\ExpireStaleCompensationRequestsAction;
use App\Actions\Organization\FindOverBilledGroupInvoiceLinesAction;
use App\Actions\Organization\SendCompensationRequestExpiryRemindersAction;
use App\Actions\Organization\SettleDueOrganizationInvoicesAction;
use App\Actions\Recording\ReconcileSessionRecordingsAction;
use App\Actions\Recording\SweepExpiredSessionRecordingsAction;
use App\Actions\Request\DeleteExpiredIdentityDocumentsAction;
use App\Actions\Safety\ReAlertSafetyFlagsAction;
use App\Actions\Safety\SendDueSafetyNoticesAction;
use App\Actions\Session\BroadcastStartedSessionsAndDiscussionsAction;
use App\Actions\Session\ClearOldSessionPinsAction;
use App\Actions\Session\FailUnheldSessionsAction;
use App\Actions\Session\NotifyParticipantsOfStartingSessionsAction;
use App\Actions\SessionEnd\AutoConfirmSessionEndsAction;
use App\Actions\SessionEnd\PruneSessionEndReviewNotesAction;
use App\Actions\Therapy\FindPaidTherapiesMissingPaymentDataAction;
use App\Actions\Transaction\AlertStuckRefundsAction;
use App\Actions\Transaction\ReconcileStalePendingOrganizationChargesAction;
use App\Actions\TwoFactor\ApplyDueTwoFactorResetsAction;
use App\Actions\User\AnonymiseClosedAccountsAction;
use App\Actions\User\ApplyDueEmailChangesAction;
use App\Actions\Video\ExpireIdleSpeakingGrantsAction;
use App\Actions\VideoConsent\SendGuardianVideoConsentRemindersAction;
use App\Actions\Visitor\ClearVisitorsAction;
use App\Actions\Visitor\SendVisitorsStatusToSuperAdminAction;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\VideoConsentReminderWindowEnum;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Services\LicenseService;
use App\Services\SafeguardingExceptionService;
use App\Services\SuspensionService;
use App\Support\SchedulerHeartbeat;
use App\Support\SchedulerOnce;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

// SCRUM-373 (architecture review): the scheduler's own locks (withoutOverlapping/onOneServer) live in
// its store too, which the deploy's cache:clear leaves alone.
//
// SCRUM-378: every schedule has a name, so it can take withoutOverlapping()/onOneServer() later
// without first changing its lock key, and so `schedule:list` reads as a list of jobs.
//
// SCRUM-504 (T10): every schedule runs onOneServer(), so two scheduler containers overlapping during a
// deploy (or a second node) can't run -- or double-send -- the same minute's task. It only holds across
// containers when SCHEDULER_CACHE_STORE is a shared store (scheduler_database). A new schedule takes it too.
// SCRUM-504 review: every withoutOverlapping() has an expiry a little above the task's longest realistic
// run, never the 24-hour default -- in a database store a killed scheduler's lock outlives the container
// (the deploy also runs `schedule:clear-cache` once the old scheduler has stopped).
Schedule::useCache(config('cache.scheduler_store'));

// SCRUM-248: resolve org charges whose Paystack webhook never arrived. A command (not a closure) so it
// can run in the background: each Paystack call can take up to PAYSTACK_TIMEOUT, and a slow run must
// not hold up the every-minute sweeps or the heartbeat. A 30-minute lock, not the default 24 hours, so
// a run killed mid-way doesn't lock the sweep out for a day. Also runnable by hand.
Artisan::command('payments:reconcile-stale-org-charges', function () {
    $this->info(json_encode(ReconcileStalePendingOrganizationChargesAction::new()->execute()));
})->purpose('Check org charges stuck in pending with Paystack and record the answer');

Schedule::command('payments:reconcile-stale-org-charges')
    ->name('reconcile-stale-org-charges')->everyFifteenMinutes()
    ->runInBackground()->withoutOverlapping(30)->onOneServer();

// SCRUM-549: refunds left PENDING or PROCESSING past PAYMENTS_STUCK_REFUND_ALERT_AFTER_DAYS (their payment's counsellor
// earnings stay out of payouts meanwhile) are looked up with Paystack and any final answer recorded; one still unsettled
// is alerted to the platform administrators, once per refund. Daily, in the morning; a background command like the
// org-charge reconciler (each refund may call Paystack), with a 30-minute lock. Also runnable by hand.
Artisan::command('payments:alert-stuck-refunds', function () {
    $this->info(json_encode(AlertStuckRefundsAction::new()->execute()));
})->purpose('Check refunds stuck in pending or processing with Paystack, and alert the administrators once about each one still unsettled');

Schedule::command('payments:alert-stuck-refunds')
    ->name('alert-stuck-refunds')->dailyAt('07:00')
    ->runInBackground()->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The stuck refund sweep failed.'));

// SCRUM-490 (TT-3.4c): session recordings -- settles stuck ones with their provider and stops and deletes any
// provider recording we don't hold in our own rooms (ReconcileSessionRecordingsAction). Runs with recording switched
// off too: deleting our copies never waits for the toggle. A background command, as the org-charge reconciler, since
// provider calls can be slow; a 30-minute lock. RECORDING_RECONCILE_ENABLED=false is its kill switch.
Artisan::command('recordings:reconcile', function () {
    if (! config('video.recording.reconcile_enabled')) {
        $this->warn('The session recording reconciler is switched off (RECORDING_RECONCILE_ENABLED).');

        if (SchedulerOnce::key('session-recordings-reconcile-off:'.now()->toDateString(), now()->addDay())) {
            Log::warning('The session recording reconciler is switched off (RECORDING_RECONCILE_ENABLED): stuck recordings and provider copies are not being cleaned up.');
        }

        return;
    }

    $this->info(json_encode(ReconcileSessionRecordingsAction::new()->execute()));
})->purpose('Settle session recordings with their provider and delete provider recordings we do not hold');

Schedule::command('recordings:reconcile')
    ->name('reconcile-session-recordings')->everyFiveMinutes()
    ->runInBackground()->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The session recording reconciler failed.'));

// SCRUM-493 (TT-3.4f): the retention sweep -- deletes recordings past their due date (our copy and the provider's)
// unless an open complaint holds them (within the hold's cap). Never gated on the recording toggle or the reconciler's
// kill switch: retention is a promise to the people recorded. Hourly, in the background (each delete may call the
// provider).
Artisan::command('recordings:sweep', function () {
    $this->info(json_encode(SweepExpiredSessionRecordingsAction::new()->execute()));
})->purpose('Delete session recordings past their retention, unless a complaint holds them');

Schedule::command('recordings:sweep')
    ->name('sweep-session-recordings')->hourly()
    ->runInBackground()->withoutOverlapping(60)->onOneServer()
    ->onFailure(fn () => Log::error('The session recording retention sweep failed.'));

// SCRUM-373: proof of life for /health/scheduler (SchedulerHealthController).
Schedule::call(fn () => SchedulerHeartbeat::beat())->name('scheduler-heartbeat')->everyMinute()->onOneServer();

// SCRUM-427: confirmed new emails become the account's once their wait is over (unless stopped meanwhile).
Schedule::call(fn () => ApplyDueEmailChangesAction::new()->execute())->name('apply-due-email-changes')->everyMinute()
    ->withoutOverlapping(10)->onOneServer()
    ->onFailure(fn () => Log::error('The email change sweep failed.'));
// SCRUM-424: two-factor resets the team scheduled apply once their wait is over (unless cancelled meanwhile).
Schedule::call(fn () => ApplyDueTwoFactorResetsAction::new()->execute())->name('apply-due-two-factor-resets')->everyMinute()
    ->withoutOverlapping(10)->onOneServer()
    ->onFailure(fn () => Log::error('The two-factor reset sweep failed.'));

// SCRUM-574 (security review): expired password-reset and account-invite tokens are removed, not left in their tables.
Schedule::command('auth:clear-resets')->name('clear-expired-password-resets')->daily()->onOneServer();
Schedule::command('auth:clear-resets invites')->name('clear-expired-account-invites')->daily()->onOneServer();

Schedule::call(fn () => NotifyParticipantsOfStartingSessionsAction::new()->execute())->name('notify-starting-sessions')->everyFiveMinutes()->onOneServer();

Schedule::call(fn () => FailUnheldSessionsAction::new()->execute())->name('fail-unheld-sessions')->everyFourHours()->onOneServer();
// SCRUM-558: a session's end nobody confirmed within limits.session_end_auto_confirm_hours is confirmed by the platform
// (or sent to an administrator when it mustn't be billed without a person), with one reminder before. Hourly: the
// window is days long; at :17, away from the every-minute and on-the-hour closures that run inline before it. Each session
// is decided under its own lock, so overlapping runs couldn't double-bill anyway.
Schedule::call(fn () => AutoConfirmSessionEndsAction::new()->execute())
    ->name('auto-confirm-session-ends')->hourlyAt(17)->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The automatic session end confirmation sweep failed.'));
// SCRUM-33: help requests nobody answered expire; help chats past their time end.
Schedule::call(fn () => SweepHelpRequestsAction::new()->execute())->name('sweep-help-requests')->everyMinute()->withoutOverlapping(5)->onOneServer()
    ->onFailure(fn () => Log::error('The urgent help sweep failed.'));
// SCRUM-32 (TT-4.3b): safety flags nobody has acknowledged re-alert the super administrators (the delayed
// job's backstop; nothing while the feature is off).
Schedule::call(fn () => ReAlertSafetyFlagsAction::new()->execute())->name('realert-safety-flags')->everyFiveMinutes()
    ->withoutOverlapping(10)->onOneServer()
    ->onFailure(fn () => Log::error('The safety flag re-alert sweep failed.'));
// SCRUM-32 (TT-4.3c): the client's and guardians' notices nobody sent or held go out at the re-alert time.
Schedule::call(fn () => SendDueSafetyNoticesAction::new()->execute())->name('send-due-safety-notices')->everyFiveMinutes()
    ->withoutOverlapping(10)->onOneServer()
    ->onFailure(fn () => Log::error('The safety notice sweep failed.'));
// SCRUM-33 (TT-4.4c): help chats' messages and notes are deleted a year after they ended.
Schedule::call(fn () => PruneHelpChatTranscriptsAction::new()->execute())->name('prune-help-chat-transcripts')->dailyAt('01:45')->withoutOverlapping(60)->onOneServer()
    ->onFailure(fn () => Log::error('The help chat transcript retention sweep failed.'));
// SCRUM-39 (TT-5.4d): old notifications, by each person's period (never an unread safety notice).
Schedule::call(fn () => PruneNotificationsAction::new()->execute())->name('prune-notifications')->dailyAt('02:30')->withoutOverlapping(60)->onOneServer()
    ->onFailure(fn () => Log::error('The notification retention sweep failed.'));
// SCRUM-447 (TT-2.9f): in-person sessions' exact map pins, a set period after the session (the landmark stays).
Schedule::call(fn () => ClearOldSessionPinsAction::new()->execute())->name('clear-old-session-pins')->dailyAt('02:45')->withoutOverlapping(60)->onOneServer()
    ->onFailure(fn () => Log::error('The session pin retention sweep failed.'));
// SCRUM-584 (SCRUM-560 M6): handled support messages, with their replies, a year after they were handled (open ones never).
Schedule::call(fn () => PruneContactMessagesAction::new()->execute())->name('prune-contact-messages')->dailyAt('03:15')->withoutOverlapping(60)->onOneServer()
    ->onFailure(fn () => Log::error('The support message retention sweep failed.'));
// SCRUM-558 (M5): a closed (decided or superseded) session end review's words and who raised them, after its retention.
Schedule::call(fn () => PruneSessionEndReviewNotesAction::new()->execute())->name('prune-session-end-review-notes')->dailyAt('03:25')->withoutOverlapping(60)->onOneServer()
    ->onFailure(fn () => Log::error('The session end review note prune failed.'));
// SCRUM-624 (SCRUM-593 M6): a ward's asks of their guardians to pay, a week after the last one for each place.
Schedule::call(fn () => PruneGuardianPaymentAsksAction::new()->execute())->name('prune-guardian-payment-asks')->dailyAt('03:40')->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The guardian payment ask prune failed.'));
// SCRUM-584 (M3 security review): failed queue jobs keep their whole payload -- a guest's email address in a support
// confirmation or reply, for one -- so they go after 30 days: long enough to look into a failure (the admin overview
// counts them; monitoring.md) without keeping those addresses for ever.
Schedule::command('queue:prune-failed --hours=720')->name('prune-failed-jobs')->dailyAt('03:45')
    ->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The failed jobs prune failed.'));

// SCRUM-504 review: expired rows in the database cache stores' tables (cache, scheduler_cache and their
// locks), which the stores never delete themselves. Tables that don't exist are skipped.
Artisan::command('cache:prune-database', function () {
    $this->info(json_encode(PruneExpiredDatabaseCacheAction::new()->execute()));
})->purpose('Delete expired rows from the database cache stores\' tables');

Schedule::command('cache:prune-database')->name('prune-database-cache')->dailyAt('03:30')
    ->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The database cache prune failed.'));

Schedule::call(fn () => BroadcastStartedSessionsAndDiscussionsAction::new()->execute())->name('broadcast-started-sessions-and-discussions')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(fn () => NotifyParticipantsOfStartingDiscussionsAction::new()->execute())->name('notify-starting-discussions')->everyMinute()->onOneServer();

Schedule::call(fn () => FailUnheldDiscussionsAction::new()->execute())->name('fail-unheld-discussions')->everyFourHours()->onOneServer();

Schedule::call(fn () => ClearVisitorsAction::new()->execute())->name('clear-visitors')->dailyAt('00:01')->onOneServer();

Schedule::call(fn () => SendVisitorsStatusToSuperAdminAction::new()->execute())->name('send-visitors-status')->dailyAt('0:00')->onOneServer();

Schedule::call(fn () => PurgeExpiredSoftDeletedCounsellorsAction::new()->execute())->name('purge-deleted-counsellors')->dailyAt('01:00')->onOneServer();

// SCRUM-367: closed accounts' personal details, after the retention period.
Schedule::call(fn () => AnonymiseClosedAccountsAction::new()->execute())->name('anonymise-closed-accounts')->dailyAt('01:30')->withoutOverlapping(120)->onOneServer();

Schedule::call(fn () => SendCompensationRequestExpiryRemindersAction::new()->execute())->name('compensation-request-expiry-reminders')->dailyAt('02:00')->onOneServer();

Schedule::call(fn () => ExpireStaleCompensationRequestsAction::new()->execute())->name('expire-stale-compensation-requests')->dailyAt('02:15')->onOneServer();

Schedule::call(fn () => SettleDueOrganizationInvoicesAction::new()->execute())->name('settle-due-organization-invoices')->dailyAt('03:00')->onOneServer();

Schedule::call(fn () => SendGuardianVideoConsentRemindersAction::new()->execute(VideoConsentReminderWindowEnum::day_before))->name('guardian-video-consent-day-before')->dailyAt('08:00')->onOneServer();

Schedule::call(fn () => SendGuardianVideoConsentRemindersAction::new()->execute(VideoConsentReminderWindowEnum::hour_before))->name('guardian-video-consent-hour-before')->everyFiveMinutes()->onOneServer();

Schedule::call(fn () => DeleteExpiredIdentityDocumentsAction::new()->execute())->name('delete-expired-identity-documents')->dailyAt('04:00')->onOneServer();

// SCRUM-338: counsellor verification documents past their retention window.
// Each deletion is logged (devops review): the files can't be restored, so the log is the trail.
Schedule::call(function () {
    LicenseService::new()->applyDocumentRetention()->each(
        fn (array $item) => Log::info('License documents removed under the retention policy.', $item)
    );
})->name('delete-expired-license-documents')->dailyAt('04:15')->onOneServer()
    ->onFailure(fn () => Log::error('The license document retention sweep failed.'));

// SCRUM-359: tells people whose suspension reached its end. Enforcement never waits for this --
// a suspension stops applying the moment its end passes (Suspension::scopeActive).
Schedule::call(fn () => SuspensionService::new()->endExpiredSuspensions())
    ->name('end-expired-suspensions')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer()
    ->onFailure(fn () => Log::error('The suspension expiry sweep failed.'));

// SCRUM-381: a safeguarding exception stops applying the moment its end passes
// (SafeguardingException::scopeActive); this records the end and, with still no guardian, pauses the
// minor's therapy again with the usual notices. Every minute, so the notices follow closely.
Schedule::call(fn () => SafeguardingExceptionService::new()->endExpiredExceptions())
    ->name('end-expired-safeguarding-exceptions')->everyMinute()->withoutOverlapping(10)->onOneServer()
    ->onFailure(fn () => Log::error('The safeguarding exception expiry sweep failed.'));

// SCRUM-381: the heads-up three days before an exception runs out (once per exception).
Schedule::call(fn () => SafeguardingExceptionService::new()->sendExpiryReminders())
    ->name('safeguarding-exception-expiry-reminders')->hourly()->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The safeguarding exception reminder sweep failed.'));

// SCRUM-31: a counsellor's verification stops counting the moment it ends (Counsellor::
// verificationState()); these send the reminders before it ends (once per window) and record, and
// tell them, when it has. Daily: the windows are days long.
Schedule::call(fn () => SendCounsellorVerificationRemindersAction::new()->execute())
    ->name('counsellor-verification-reminders')->dailyAt('05:00')->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The counsellor verification reminder sweep failed.'));
Schedule::call(fn () => RecordEndedCounsellorVerificationsAction::new()->execute())
    ->name('record-ended-counsellor-verifications')->dailyAt('05:15')->withoutOverlapping(30)->onOneServer()
    ->onFailure(fn () => Log::error('The ended counsellor verification sweep failed.'));

// TT-3.2f-h/SCRUM-325: every minute, not every five -- with the 5-minute default timeout, a
// five-minute sweep would let an idle grant linger for up to ~10 minutes.
Schedule::call(fn () => ExpireIdleSpeakingGrantsAction::new()->execute())->name('expire-idle-speaking-grants')->everyMinute()->withoutOverlapping(5)->onOneServer();

// SCRUM-353: the seeded "Chat Demo" sessions and discussion are created live (now - 10 min to
// now + 1 hour), so an hour after seeding their end time has passed and the demo chat pages have
// nothing to send into. This makes them live again without a reseed. Local only, and only the seeded
// demo therapy and group's own records -- never anything matched by name alone (security review).
Artisan::command('demo:refresh-chat', function () {
    if (! app()->environment('local')) {
        $this->error('Only available in the local environment.');

        return 1;
    }

    $demoTherapies = Therapy::query()->where('name', 'Chat Demo Individual Therapy')->pluck('id');
    $demoGroups = GroupTherapy::query()->where('name', 'Chat Demo Group Therapy')->pluck('id');
    $window = ['start_time' => now()->subMinutes(10), 'end_time' => now()->addHour(), 'status' => 'in_session'];

    $sessions = Session::query()
        ->whereIn('name', ['Chat Demo Live Session', 'Chat Demo Group Live Session'])
        ->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('for_type', Therapy::class)->whereIn('for_id', $demoTherapies))
            ->orWhere(fn ($q) => $q->where('for_type', GroupTherapy::class)->whereIn('for_id', $demoGroups)))
        ->update($window);
    $discussions = Discussion::query()
        ->where('name', 'Chat Demo Discussion')
        ->where('for_type', Therapy::class)->whereIn('for_id', $demoTherapies)
        ->update($window);

    $this->info("Refreshed {$sessions} demo session(s) and {$discussions} demo discussion(s): live until ".now()->addHour()->format('H:i').'.');

    return 0;
})->purpose('Make the seeded Chat Demo sessions and discussion live again (local only)');

// SCRUM-141: lists PAID therapies and group therapies whose payment settings were wiped by the
// pre-SCRUM-140 bug, with their owners, so someone can ask them to set the price again. Changes
// nothing. Exits 1 when it finds any. Run it by hand or as a report -- never as a deploy gate: only
// the owners can fix the data, and deploy.sh stays in maintenance mode on a failing step.
//
// SCRUM-569 (SCRUM-561 M7): therapies started while payments were simulated (free for good) are not counted -- they never
// set the exit code. When there are any, they are listed after the real ones under their own "Simulated" heading.
Artisan::command('payments:audit-paid-therapies', function () {
    [$simulated, $rows] = FindPaidTherapiesMissingPaymentDataAction::new()->execute()->partition(fn (array $row) => $row['simulated']);
    $headers = ['Type', 'ID', 'Name', 'Owner', 'Missing'];
    $toRows = fn ($rows) => $rows->map(fn (array $row) => [
        $row['type'], $row['id'], $row['name'], $row['owner'], implode(', ', $row['missing']),
    ])->values()->all();

    if ($rows->isEmpty()) {
        $this->info('No paid therapy or group therapy is missing its payment settings.');
    } else {
        $this->table($headers, $toRows($rows));
        $this->warn("{$rows->count()} record(s) need their owner to set the payment settings again.");
    }

    if ($simulated->isNotEmpty()) {
        $this->newLine();
        $this->line("Simulated: {$simulated->count()} started while payments were simulated (free for good, not counted above).");
        $this->table($headers, $toRows($simulated));
    }

    return $rows->isEmpty() ? 0 : 1;
})->purpose('List paid therapies and group therapies with missing payment settings (amount, currency, per)');

// SCRUM-288 (Q7): who is paused for a missing guardian right now -- minors (and accounts with no
// date of birth, which count as minors) with no active guardian, by id, with what they have open.
// Read-only; run before deploying so the user can decide about the no-date-of-birth accounts.
Artisan::command('guardians:report-unguarded-minors', function () {
    $found = FindMinorsWithoutActiveGuardianAction::new()->execute();
    $headers = ['User ID', 'Open therapies', 'Group memberships', 'Upcoming sessions', 'Pending proposals'];
    $toRows = fn ($rows) => $rows->map(fn (array $row) => [
        $row['id'], $row['openTherapies'], $row['groupMemberships'], $row['upcomingSessions'], $row['pendingProposals'],
    ])->all();

    foreach ([
        FindMinorsWithoutActiveGuardianAction::NO_DOB => 'No date of birth',
        FindMinorsWithoutActiveGuardianAction::KNOWN_MINOR => 'Known minor (under 18)',
    ] as $group => $label) {
        $rows = $found[$group];
        $this->info("{$label}: {$rows->count()} account(s), {$rows->filter(fn (array $row) => $row['openTherapies'] || $row['groupMemberships'])->count()} with an open therapy or group.");

        if ($rows->isNotEmpty()) {
            $this->table($headers, $toRows($rows));
        }
    }

    return 0;
})->purpose('List minors (and accounts with no date of birth) whose therapies are paused for a missing guardian. Read-only.');

// SCRUM-596: retainer invoice lines that over-billed group therapy before the fix (FindOverBilledGroupInvoiceLinesAction:
// a FREE session, a member whose billing config left group therapy out, a group paid for once per therapy billed again
// for a later session). SCRUM-616: and every other retainer line for a group session (retainer_covers_no_groups) -- a
// retainer covers no group place now; a settled one of those was billed rightly then and needs nothing, and --fix leaves a
// real (not simulated) unsettled one alone unless --include-old-rule is given (it stays listed as "real: ask the product
// owner" and keeps the exit code at 1). Lists every one: a fixable line's invoice isn't settled yet (OPEN, or FAILED -- a retry works the
// amount out from its lines again); a SETTLED one's lines are for a manual credit to the organisation; a PENDING one is
// being settled now (run it again once that resolves). With --fix, hard-deletes the fixable lines (each re-checked under
// its invoice's lock) -- and an OPEN/FAILED invoice left with no lines, only once its period has ended, if it wasn't
// opened while payments were simulated and no payment was recorded against it (FindOverBilledGroupInvoiceLinesAction::fix)
// -- and lists the rest. Run it without --fix first and keep that output. Never from deploy.sh or the scheduler.
// Exits 1 while a real (not simulated) line is left that someone can act on here (fixable, or PENDING) -- a real
// unsettled retainer_covers_no_groups line included; lines on SETTLED invoices only need a manual credit (or nothing) and
// don't change the exit code.
Artisan::command('organizations:report-group-overbilling {--fix} {--include-old-rule}', function () {
    $finder = FindOverBilledGroupInvoiceLinesAction::new();
    $rows = $finder->execute();

    if ($rows->isEmpty()) {
        $this->info('No retainer invoice line bills a group therapy.');

        return 0;
    }

    $settled = OrganizationInvoiceStatusEnum::settled->value;
    $removed = collect();
    $invoicesDeleted = collect();
    $invoicesKept = collect();
    $invoicesLeftEmpty = collect();

    // SCRUM-616 (review): a real (not simulated) line billed rightly under the rule before SCRUM-616 is removed only with
    // --include-old-rule -- a member was let into that session under the retainer, so removing it is the product owner's call.
    $heldBack = fn (array $row) => $row['reason'] === FindOverBilledGroupInvoiceLinesAction::RETAINER_COVERS_NO_GROUPS
        && ! $row['line']->organizationInvoice?->is_simulated
        && ! $this->option('include-old-rule');

    if ($this->option('fix')) {
        foreach ($rows->where('fixable', true)->reject($heldBack) as $row) {
            $outcome = $finder->fix($row['line']);

            if ($outcome === FindOverBilledGroupInvoiceLinesAction::NOT_REMOVED) {
                continue;
            }

            $removed->push($row['line']->id);
            match ($outcome) {
                FindOverBilledGroupInvoiceLinesAction::REMOVED_WITH_INVOICE => $invoicesDeleted->push($row['line']->organization_invoice_id),
                FindOverBilledGroupInvoiceLinesAction::REMOVED_INVOICE_KEPT => $invoicesKept->push($row['line']->organization_invoice_id),
                FindOverBilledGroupInvoiceLinesAction::REMOVED_INVOICE_LEFT_EMPTY => $invoicesLeftEmpty->push($row['line']->organization_invoice_id),
                default => null,
            };
        }

        $rows = $rows->reject(fn (array $row) => $removed->contains($row['line']->id))->values();
    }

    if ($rows->isNotEmpty()) {
        $this->table(
            ['Line', 'Invoice', 'Invoice status', 'Simulated', 'Organisation', 'Group', 'Session', 'Member', 'Counsellor', 'Amount (minor units)', 'Reason', 'Action'],
            $rows->map(fn (array $row) => [
                $row['line']->id,
                $row['line']->organization_invoice_id,
                $row['line']->organizationInvoice?->status,
                $row['line']->organizationInvoice?->is_simulated ? 'yes' : 'no',
                $row['line']->organizationInvoice?->organization_id,
                $row['line']->session?->for_id,
                $row['line']->session_id,
                $row['line']->user_id,
                $row['line']->counsellor_id,
                ($row['line']->net_amount + $row['line']->fee_amount).' '.$row['line']->currency,
                $row['reason'],
                match (true) {
                    $row['fixable'] && $heldBack($row) => 'real: ask the product owner (--fix --include-old-rule removes it)',
                    $row['fixable'] => $this->option('fix') ? 'not removed (changed meanwhile) -- run again' : 'remove with --fix',
                    // SCRUM-616: billed rightly under the rule of its time, and paid -- nothing to credit.
                    $row['line']->organizationInvoice?->status === $settled && $row['reason'] === FindOverBilledGroupInvoiceLinesAction::RETAINER_COVERS_NO_GROUPS => 'settled under the earlier rule -- nothing to do',
                    $row['line']->organizationInvoice?->status === $settled => 'credit by hand',
                    default => 'being settled -- run again later',
                },
            ])->all()
        );
    }

    if ($removed->isNotEmpty()) {
        $this->info("Removed {$removed->count()} line(s) from unsettled invoices: {$removed->implode(', ')}.");
    }

    if ($invoicesDeleted->isNotEmpty()) {
        $this->info("Deleted {$invoicesDeleted->count()} invoice(s) left with no lines: {$invoicesDeleted->unique()->implode(', ')}.");
    }

    if ($invoicesLeftEmpty->isNotEmpty()) {
        $this->info("Left {$invoicesLeftEmpty->unique()->count()} invoice(s) empty, because their period hasn't ended or they were opened while payments were simulated (settlement skips an empty invoice): {$invoicesLeftEmpty->unique()->implode(', ')}.");
    }

    if ($invoicesKept->isNotEmpty()) {
        $this->warn("Kept {$invoicesKept->unique()->count()} invoice(s) left with no lines, because a settlement payment was recorded against them: {$invoicesKept->unique()->implode(', ')}.");
    }

    $isSettled = fn (array $row) => $row['line']->organizationInvoice?->status === $settled;
    $settledOldRule = fn (array $row) => $isSettled($row) && $row['reason'] === FindOverBilledGroupInvoiceLinesAction::RETAINER_COVERS_NO_GROUPS;
    $actionable = $rows->reject($isSettled)->reject(fn (array $row) => (bool) $row['line']->organizationInvoice?->is_simulated);
    $this->warn("{$rows->count()} group line(s) left: {$rows->where('fixable', true)->count()} on unsettled invoices, "
        .$rows->filter($isSettled)->reject($settledOldRule)->count().' on settled ones (credit by hand), '
        .$rows->filter($settledOldRule)->count().' settled under the earlier rule (nothing to do), '
        .$rows->filter(fn (array $row) => (bool) $row['line']->organizationInvoice?->is_simulated)->count().' simulated (no money moved).');

    return $actionable->isEmpty() ? 0 : 1;
})->purpose('List retainer invoice lines for group therapy (SCRUM-596 over-billing; SCRUM-616: a retainer covers no group now); --fix removes the ones on unsettled invoices');

// SCRUM-382: accounts that were already paused before every way into the pause ran the loss handling
// (an approved dob change, or simply being a minor with no guardian when SCRUM-288 shipped) were
// never taken out of their calls or told. One-off: runs it (HandleGuardianLossAction, queued) once
// for every account paused now with an open therapy or group. Once per account, ever (a marker in the
// scheduler's store, which the deploy's cache:clear leaves alone), so running it again is harmless.
// --dry-run lists the ids and changes nothing.
Artisan::command('guardians:announce-existing-pauses {--dry-run}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $found = FindMinorsWithoutActiveGuardianAction::new()->execute();
    $ids = $found[FindMinorsWithoutActiveGuardianAction::NO_DOB]
        ->concat($found[FindMinorsWithoutActiveGuardianAction::KNOWN_MINOR])
        ->filter(fn (array $row) => $row['openTherapies'] || $row['groupMemberships'])
        ->pluck('id')
        ->sort()
        ->values();

    if ($dryRun) {
        $this->info("Would announce the pause of {$ids->count()} account(s)".($ids->isNotEmpty() ? ': '.$ids->implode(', ') : '.'));

        return 0;
    }

    // Claimed and queued one account at a time: a queueing failure gives that account's marker back
    // (so a re-run tries it again), is logged and counted, and doesn't stop the rest.
    $announced = collect();
    $failed = collect();
    $skipped = 0;

    foreach ($ids as $id) {
        $key = "guardian-pause-existing:{$id}";

        if (! SchedulerOnce::key($key, now()->addYears(10))) {
            $skipped++;

            continue;
        }

        try {
            HandleGuardianLossAction::new()->schedule($id, HandleGuardianLossAction::EXISTING_PAUSE);
            $announced->push($id);
        } catch (Throwable $th) {
            SchedulerOnce::forget($key);
            Log::error('Could not queue the announcement of an existing pause.', ['ward' => $id, 'error' => $th->getMessage()]);
            $failed->push($id);
        }
    }

    if ($announced->isNotEmpty()) {
        Log::info('guardian_access.existing_pauses_announced', ['wards' => $announced->all()]);
    }

    $this->info("Queued the pause announcement for {$announced->count()} account(s)"
        .($announced->isNotEmpty() ? ': '.$announced->implode(', ') : '.')
        ." Skipped {$skipped} already announced.");

    if ($failed->isNotEmpty()) {
        $this->error("Could not queue {$failed->count()} account(s): {$failed->implode(', ')}. Run it again to retry them.");

        return 1;
    }

    return 0;
})->purpose('One-off: take every account already paused for a missing guardian out of live calls and tell them and their counsellors, once.');

// SCRUM-338: applies the license document retention policy now, to everything already past its
// window (the same rules the daily 04:15 sweep uses). --dry-run lists what would go.
Artisan::command('licenses:apply-retention {--dry-run}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $removed = LicenseService::new()->applyDocumentRetention($dryRun);
    if (! $dryRun) {
        $removed->each(fn (array $item) => Log::info('License documents removed under the retention policy.', $item));
    }

    $this->table(['License', 'Reason', 'Number cleared'], $removed->map(fn ($item) => [
        $item['license'], $item['reason'], $item['clearNumber'] ? 'yes' : 'no',
    ])->all());
    $this->info(($dryRun ? 'Would remove' : 'Removed').' documents of '.$removed->count().' license(s).');

    return 0;
})->purpose('Delete counsellor license documents that are past their retention window');

// SCRUM-338: before the fix, rejecting a counsellor verification request validated its licenses.
// Un-validates licenses that only ever appeared on rejected requests; lists (doesn't change) their
// licensing authorities for an admin to check by hand.
Artisan::command('licenses:repair-rejected-validations {--dry-run}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $result = LicenseService::new()->repairRejectedVerificationValidations($dryRun);
    if (! $dryRun && $result['licenses']) {
        Log::info('Licenses un-validated by licenses:repair-rejected-validations.', ['licenses' => $result['licenses']]);
    }

    $this->info(($dryRun ? 'Would un-validate' : 'Un-validated').' '.count($result['licenses']).' license(s)'
        .($result['licenses'] ? ': '.implode(', ', $result['licenses']) : '.'));

    if ($result['authorities']->isNotEmpty()) {
        $this->warn('Validated licensing authorities on those licenses -- check by hand, not changed:');
        $this->table(['Authority', 'Name'], $result['authorities']->map(fn ($a) => [$a->id, $a->name])->all());
    }

    return 0;
})->purpose('Un-validate licenses that were wrongly validated by a rejected verification request');

// SCRUM-594: a one-off, read-only report of what successful group payments collected but recorded as nobody's (the part
// beyond the old counsellors' percentage, or a label-only "organisation pays" that made no earnings). Changes nothing --
// run it by hand on each server and keep the output; never from deploy.sh or the scheduler. Exits 1 while a real (not
// simulated), un-refunded payment has an unallocated amount, so someone decides what happens to it.
Artisan::command('group-payments:report-unallocated', function () {
    $rows = FindUnallocatedGroupPaymentsAction::new()->execute();

    if ($rows->isEmpty()) {
        $this->info('Every successful group payment is fully recorded as counsellor earnings.');

        return 0;
    }

    $this->table(
        ['Transaction', 'Created', 'Group', 'Paid by', 'Simulated', 'Refunded', 'Amount', 'Recorded as earnings', 'Unallocated', 'Currency'],
        $rows->map(fn (array $row) => [
            $row['transaction']->id,
            $row['transaction']->created_at?->toDateTimeString(),
            $row['group_id'],
            $row['kind'],
            $row['transaction']->is_simulated ? 'yes' : 'no',
            $row['refunded'] ? 'yes' : 'no',
            $row['transaction']->amount,
            $row['allocated'],
            $row['unallocated'],
            $row['transaction']->currency,
        ])->all()
    );

    $this->info('Amounts are in minor units. Totals unallocated:');
    $this->table(
        ['Currency', 'Simulated', 'Payments', 'Unallocated'],
        $rows->groupBy(fn (array $row) => $row['transaction']->currency.'|'.($row['transaction']->is_simulated ? 'yes' : 'no'))
            ->map(function ($group, string $key) {
                [$currency, $simulated] = explode('|', $key);

                return [$currency, $simulated, $group->count(), $group->sum('unallocated')];
            })->values()->all()
    );

    // Devops review: a refunded payment needs no decision (the money went back), so it doesn't fail the run.
    return $rows->contains(fn (array $row) => ! $row['transaction']->is_simulated && ! $row['refunded']) ? 1 : 0;
})->purpose('List successful group payments whose amount was not all recorded as counsellor earnings (read-only)');
