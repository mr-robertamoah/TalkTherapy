<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\VideoException;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Support\VideoJoinLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-491 (TT-3.4d): either person withdraws -- at any time, whatever the recording's status (asked for, starting,
// running, stopping, processing, available), during the session or after it. Only the two people in the session (a
// 1:1 therapy's client and counsellor); anyone else gets the video gate's generic denial. Never gated on
// SessionRecordingFeature::isOn() or the eligibility gate: withdrawing and deleting must work with recording off.
//
// 1. Under the session's row lock (the one the ask and each agreement take), a withdraw row through
//    SessionRecordingConsent::record() -- from then on SessionRecordingConsent::sessionHasWithdrawal() refuses any new
//    ask or agreement, and the start's conditional updates refuse too. Not written twice in a row by one person.
// 2. Then every recording of the session not already deleted: StopSessionRecordingAction (so stop_requested_at is
//    set and a start in flight abandons what it started -- the SCRUM-490 rule) and DeleteSessionRecordingAction with
//    reason consent_withdrawn. No transaction is open while the provider is called. A recording that couldn't be
//    deleted now is logged; the reconciler finishes it (it runs deleteSessionRecordings() for every session with a
//    withdrawal and a recording not yet deleted).
class WithdrawSessionRecordingConsentAction extends Action
{
    public function execute(Session $session, User $user): void
    {
        if (! $session->for instanceof Therapy || $session->isNotParticipant($user)) {
            throw new VideoException(EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN, 422);
        }

        DB::transaction(function () use ($session, $user) {
            VideoJoinLock::lockSessionRows($session);

            if (SessionRecordingConsent::currentFor($session->id, $user->id)?->decision === SessionRecordingConsentDecisionEnum::withdraw) {
                return;
            }

            $latest = SessionRecording::query()->where('session_id', $session->id)->latest('id')->first();
            SessionRecordingConsent::record($session, $user, SessionRecordingConsentDecisionEnum::withdraw, $latest);
        });

        $this->deleteSessionRecordings($session->id);
    }

    // Stops and deletes every recording of the session not deleted yet. How many are deleted now.
    public function deleteSessionRecordings(int $sessionId): int
    {
        return SessionRecording::query()
            ->where('session_id', $sessionId)
            ->where('status', '!=', SessionRecordingStatusEnum::deleted->value)
            ->lazyById()
            ->filter(function (SessionRecording $recording) {
                try {
                    StopSessionRecordingAction::new()->execute($recording);
                } catch (Throwable $exception) {
                    // The delete path stops it again (best effort); the reconciler after that.
                    Log::warning('A withdrawn session recording could not be stopped at the provider; it is deleted anyway.', [
                        'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                    ]);
                }

                try {
                    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::consent_withdrawn);

                    return true;
                } catch (Throwable $exception) {
                    Log::error('A withdrawn session recording could not be deleted yet; the reconciler will retry.', [
                        'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                    ]);

                    return false;
                }
            })
            ->count();
    }
}
