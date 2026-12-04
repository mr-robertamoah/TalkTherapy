<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\VideoException;
use App\Jobs\DeleteWithdrawnSessionRecordingsJob;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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
// consent_withdrawn (the SCRUM-490 rule: through StopSessionRecordingAction, then the delete path); the reconciler
// deletes whatever a failed job leaves.
class WithdrawSessionRecordingConsentAction extends Action
{
    public function execute(Session $session, User $user): void
    {
        if (! $this->mayWithdraw($session, $user)) {
            throw new VideoException(EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN, 422);
        }

        DB::transaction(function () use ($session, $user) {
            Session::withTrashed()->whereKey($session->id)->lockForUpdate()->get(['id']);

            if (SessionRecordingConsent::currentFor($session->id, $user->id)?->decision !== SessionRecordingConsentDecisionEnum::withdraw) {
                $latest = SessionRecording::query()->where('session_id', $session->id)->latest('id')->first();
                SessionRecordingConsent::record($session, $user, SessionRecordingConsentDecisionEnum::withdraw, $latest);
            }

            $this->markStopped($session->id);
        });

        if (SessionRecording::query()->where('session_id', $session->id)->where('status', '!=', SessionRecordingStatusEnum::deleted->value)->exists()) {
            DeleteWithdrawnSessionRecordingsJob::dispatch($session->id)->afterCommit();
        }
    }

    private function mayWithdraw(Session $session, User $user): bool
    {
        if ($session->for_type !== Therapy::class) {
            return false;
        }

        $therapy = Therapy::withTrashed()->find($session->for_id);

        if ($therapy && $therapy->addedby_type === User::class && (int) $therapy->addedby_id === (int) $user->id) {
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
            ->lockForUpdate()
            ->get()
            ->each(fn (SessionRecording $recording) => $recording->status === SessionRecordingStatusEnum::recording
                ? $recording->transition([SessionRecordingStatusEnum::recording], SessionRecordingStatusEnum::stopping)
                : $recording->transition([SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::consenting], SessionRecordingStatusEnum::not_recorded));
    }
}
