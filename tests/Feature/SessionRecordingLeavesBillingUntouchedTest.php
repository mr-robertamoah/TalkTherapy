<?php

use App\Actions\Recording\DeleteSessionRecordingAction;
use App\Actions\Recording\ReconcileSessionRecordingsAction;
use App\Actions\Session\FailUnheldSessionsAction;
use App\Enums\SessionAttendanceStatusEnum;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Jobs\CopyInSessionRecordingJob;
use App\Jobs\StartSessionRecordingJob;
use App\Jobs\StopSessionRecordingJob;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\OrganizationInvoiceLine;
use App\Models\Session;
use App\Models\SessionAttendance;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VideoSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// SCRUM-490 (TT-3.4c): recording never touches billing (the SCRUM-29 design), modelled on
// VideoRejoinLeavesBillingUntouchedTest. Starting, stopping, deleting and reconciling a recording leave the session's
// status, attendance, earnings, transactions and organisation invoice lines exactly as they were, and the scheduler
// treats the session the same as one never recorded.

function srbSession(Therapy $therapy): Session
{
    return Session::factory()->create([
        'for_id' => $therapy->id, 'for_type' => Therapy::class, 'type' => 'ONLINE',
        'status' => SessionStatusEnum::in_session_confirmation->value,
        'start_time' => now()->subMinutes(10), 'end_time' => now()->addMinutes(50),
    ]);
}

function srbSnapshot(Session $session): array
{
    $session = $session->fresh();

    return [
        'status' => $session->status,
        'ended_at' => $session->ended_at,
        'attendances' => DB::table('session_attendances')->orderBy('id')->get()->toArray(),
        'earnings' => DB::table('counsellor_earnings')->orderBy('id')->get()->toArray(),
        'transactions' => DB::table('transactions')->orderBy('id')->get()->toArray(),
        'invoice_lines' => DB::table('organization_invoice_lines')->orderBy('id')->get()->toArray(),
    ];
}

test('recording a session -- start, stop, delete, reconcile -- leaves the session, attendance and money untouched', function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
    // SCRUM-493: the copy-in is held back here (its own tests are in SessionRecordingPlaybackTest).
    Queue::fake([CopyInSessionRecordingJob::class]);
    Notification::fake();

    $client = User::factory()->adult()->create();
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'anonymous' => false,
    ]);
    $session = srbSession($therapy);
    $control = srbSession($therapy);

    // Rows already there, so "left alone" is proved, not just "nothing written".
    $transaction = Transaction::factory()->create(['user_id' => $client->id, 'for_type' => Session::class, 'for_id' => $session->id]);
    CounsellorEarning::factory()->create(['transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id]);
    OrganizationInvoiceLine::factory()->create(['session_id' => $session->id, 'user_id' => $client->id, 'counsellor_id' => $counsellor->id]);
    SessionAttendance::query()->create([
        'session_id' => $session->id, 'user_id' => $client->id, 'status' => SessionAttendanceStatusEnum::present->value,
        'marked_by_counsellor_id' => $counsellor->id, 'marked_at' => now(),
    ]);
    $before = srbSnapshot($session);

    $videoSession = VideoSession::create(['session_id' => $session->id, 'provider' => 'fake', 'provider_room_id' => "fake-session-{$session->id}", 'started_at' => now()]);
    $recording = SessionRecording::create([
        'video_session_id' => $videoSession->id, 'session_id' => $session->id, 'requested_by_user_id' => $counsellorUser->id,
        'status' => SessionRecordingStatusEnum::consenting, 'provider' => 'fake',
    ]);
    foreach ([$client, $counsellorUser] as $person) {
        SessionRecordingConsent::record($session, $person, SessionRecordingConsentDecisionEnum::agree, $recording);
    }

    StartSessionRecordingJob::dispatchSync($recording->id);
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and(srbSnapshot($session))->toEqual($before);

    StopSessionRecordingJob::dispatchSync($recording->id);
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and(srbSnapshot($session))->toEqual($before);

    $this->travel(15)->minutes();
    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->provider_ready_at)->not->toBeNull()
        ->and(srbSnapshot($session))->toEqual($before);

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::participant_request);
    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and(srbSnapshot($session))->toEqual($before);

    // Past its end, the scheduler treats it exactly as the same session never recorded.
    $this->travel(2)->hours();
    FailUnheldSessionsAction::new()->execute();

    expect($session->fresh()->status)->toBe($control->fresh()->status)
        ->and($control->fresh()->status)->toBe(SessionStatusEnum::failed->value);

    $after = srbSnapshot($session);
    expect(collect($after)->except(['status', 'ended_at'])->all())
        ->toEqual(collect($before)->except(['status', 'ended_at'])->all());
});
