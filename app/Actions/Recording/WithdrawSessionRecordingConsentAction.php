<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\VideoException;
use App\Jobs\DeleteWithdrawnSessionRecordingsJob;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Support\RecordingComplaintHold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// SCRUM-491 (TT-3.4d): either person withdraws -- at any time, whatever the recording's status (asked for, starting,
// running, stopping, processing, available), during the session or after it. Never gated on
// SessionRecordingFeature::isOn() or the eligibility gate: withdrawing and deleting must work with recording off.
//
// Who may (security review H1/M2 -- withdrawal must stay reachable for the people who were recorded, even once the
// session or therapy is deleted or the counsellor has changed): the 1:1 therapy's client (trashed included), anyone
// with a consent answer in the session, or whoever asked for one of its recordings. The caller loads the session with
// trashed ones. Anyone else gets the video gate's generic denial. Security re-check L1: the therapy's CURRENT
// counsellor is not let in by that alone -- a counsellor assigned later must not be able to withdraw for (and so
// delete) past sessions they weren't in; the counsellor who was there asked for the recording or answered.
//
// The request does only database work (devops review R1), under the session's row lock (the one the ask and each
// agreement take): a withdraw row through SessionRecordingConsent::record() (not repeated by the same person) --
// from then on SessionRecordingConsent::sessionHasWithdrawal() refuses any new ask or agreement and the start's
// conditional updates refuse too -- then a stop asked for (stop_requested_at) on every recording not deleted, a
// request still waiting for answers not_recorded and a running recording stopping. After commit,
// DeleteWithdrawnSessionRecordingsJob (urgent queue) stops them at the provider and deletes every one with
// consent_withdrawn -- unless an open complaint holds the session and the person withdrawing isn't the client (the
// user's decision, security review M1): then the recordings are only stopped and kept, marked withdrawal_pending_at,
// and the reconciler deletes them once nothing holds them (RecordingComplaintHold). Both cases log a notice when a
// complaint was open. Either way through StopSessionRecordingAction, then the delete path (the SCRUM-490 rule); the
// reconciler deletes whatever a failed job leaves.
//
// SCRUM-493 (TT-3.4f): a participant's "delete this session's recording" and an account's erasure are this same
// withdrawal (the user's rule: same complaint rule, same delete path), with their own deletion reason
// (participant_request, account_erased) for what is deleted at once. A deferred one is deleted later by the reconciler as
// consent_withdrawn.
//
// SCRUM-493, the user's decision D4 (narrows "the client's withdrawal always deletes at once"): it is also deferred when
// the person withdrawing is the reported person of an open complaint holding the session (the report's named user --
// RecordingComplaintHold::isReportedPerson), client included, or when their account is suspended. Deferred as above:
// marked withdrawal_pending_at and deleted by the reconciler once nothing holds the recording (or the hold's cap is
// reached) -- for a suspended person with no complaint open, that is the reconciler's next run.
class WithdrawSessionRecordingConsentAction extends Action
{
    public function execute(Session $session, User $user, SessionRecordingDeletionReasonEnum $reason = SessionRecordingDeletionReasonEnum::consent_withdrawn): void
    {
        if (! $this->mayWithdraw($session, $user)) {
            throw new VideoException(EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN, 422);
        }

        $reportIds = [];
        $deferred = false;
        $suspended = (bool) $user->activeSuspension();

        DB::transaction(function () use ($session, $user, $suspended, &$reportIds, &$deferred) {
            Session::withTrashed()->whereKey($session->id)->lockForUpdate()->get(['id']);

            // The user's decision (security review M1): under an open complaint only the client's withdrawal deletes at
            // once. Read under the lock (L3). D4: not even the client's when they are the person complained about, and
            // nobody's while their account is suspended.
            $reportIds = RecordingComplaintHold::openReportIdsFor($session);
            $deferred = $suspended
                || ($reportIds !== [] && (! $this->isClient($session, $user) || RecordingComplaintHold::isReportedPerson($reportIds, $user)));

            if (SessionRecordingConsent::currentFor($session->id, $user->id)?->decision !== SessionRecordingConsentDecisionEnum::withdraw) {
                $latest = SessionRecording::query()->where('session_id', $session->id)->latest('id')->first();
                SessionRecordingConsent::record($session, $user, SessionRecordingConsentDecisionEnum::withdraw, $latest);
            }

            $this->markStopped($session->id);

            if ($deferred) {
                $this->notDeleted($session->id)->whereNull('withdrawal_pending_at')->update(['withdrawal_pending_at' => now()]);
            }
        });

        $recordingIds = $this->notDeleted($session->id)->pluck('id')->all();

        if ($recordingIds === []) {
            return;
        }

        if ($deferred) {
            // Stopped (kept) now; deleted by the reconciler once nothing holds them (consent_withdrawn).
            EndSessionRecordingsAction::queue($session->id);
            Log::notice('A withdrawal from session recording was deferred by an open complaint; the recordings are kept until it closes.', [
                'session_id' => $session->id, 'session_recording_ids' => $recordingIds, 'report_ids' => $reportIds, 'suspended' => $suspended,
            ]);

            return;
        }

        DeleteWithdrawnSessionRecordingsJob::dispatch($session->id, $reason->value)->afterCommit();

        if ($reportIds !== []) {
            Log::notice('A client\'s withdrawal deleted session recordings held by an open complaint.', [
                'session_id' => $session->id, 'session_recording_ids' => $recordingIds, 'report_ids' => $reportIds,
            ]);
        }
    }

    // The therapy's client (deleted therapies too). Judgment call: by the therapy's client, so a former client let in
    // only by their consent answer counts as "someone else" for the complaint rule.
    private function isClient(Session $session, User $user): bool
    {
        return self::isClientOf($session->for_type === Therapy::class ? Therapy::withTrashed()->find($session->for_id) : null, $user);
    }

    // SCRUM-493 (review R7): the one "is this person the 1:1 therapy's client" check for recordings (playback's role too).
    public static function isClientOf(?Therapy $therapy, User $user): bool
    {
        return $therapy && $therapy->addedby_type === User::class && (int) $therapy->addedby_id === (int) $user->id;
    }

    private function notDeleted(int $sessionId)
    {
        return SessionRecording::query()->where('session_id', $sessionId)->where('status', '!=', SessionRecordingStatusEnum::deleted->value);
    }

    // SCRUM-492 (review 14): also GetSessionRecordingStateAction's canWithdraw, so the control shows only for whoever
    // this action would let in.
    public function mayWithdraw(Session $session, User $user): bool
    {
        if ($session->for_type !== Therapy::class) {
            return false;
        }

        if ($this->isClient($session, $user)) {
            return true;
        }

        return SessionRecordingConsent::query()->where('session_id', $session->id)->where('user_id', $user->id)->exists()
            || SessionRecording::query()->where('session_id', $session->id)->where('requested_by_user_id', $user->id)->exists();
    }

    // Everything that needs no provider call, so the person sees recording end at once.
    private function markStopped(int $sessionId): void
    {
        SessionRecording::query()
            ->where('session_id', $sessionId)
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(SessionRecordingStatusEnum::stoppable()))
            ->whereNull('stop_requested_at')
            ->update(['stop_requested_at' => now()]);

        SessionRecording::query()
            ->where('session_id', $sessionId)
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf([
                SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::consenting, SessionRecordingStatusEnum::recording,
            ]))
            // Security re-check L3: a locking read sees the latest committed status (a plain read in this transaction
            // could still see a starting -> recording that committed after its snapshot, and leave it running).
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            // SCRUM-615: a block closure with no return value -- transition() returns false when its conditional update
            // changes no row, and each() stops at the first false, leaving every later recording running.
            ->each(function (SessionRecording $recording): void {
                if ($recording->status === SessionRecordingStatusEnum::recording) {
                    $recording->transition([SessionRecordingStatusEnum::recording], SessionRecordingStatusEnum::stopping);

                    return;
                }

                $recording->transition([SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::consenting], SessionRecordingStatusEnum::not_recorded);
            });
    }
}
