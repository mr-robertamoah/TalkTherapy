<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\RecordingNotAllowedException;
use App\Exceptions\RecordingWordingChangedException;
use App\Exceptions\VideoException;
use App\Jobs\StartSessionRecordingJob;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\User;
use App\Support\VideoJoinLock;
use Illuminate\Support\Facades\DB;

// SCRUM-491 (TT-3.4d): one of the two people, in the call, agrees to a request to record -- the client or the counsellor (asking
// isn't agreeing, so the counsellor agrees here too). The eligibility gate runs first (a non-participant gets the
// video gate's generic denial; recording switched off or the session no longer recordable refuses). The recording is
// looked up only among this session's own, never by its id alone.
//
// Under the session's row lock (the one a withdrawal takes): no withdrawal in the session, the request still open
// (consenting, no stop asked for, window not closed), then the answer -- through SessionRecordingConsent::record()
// only, naming THIS recording (an agreement to an earlier one doesn't count). The agreement that completes the pair
// marks the request consented_at and queues the start once, after commit; the start re-checks everything when it
// runs. Agreeing again is a no-op.
//
// SCRUM-492 (security review M2): the agreement names the consent wording version the person was shown; anything but the
// current version (config video.recording.consent_wording_version) is refused with RecordingWordingChangedException
// (409 wording_changed) before anything is recorded -- after the gate, so a non-participant still learns nothing.
//
// There is no decline: someone who doesn't want to be recorded just doesn't agree, and the request ends at its expiry
// like one nobody answered (the user's decision -- nothing observable tells the two apart).
class AgreeToRecordSessionAction extends Action
{
    public const NOT_OPEN = 'This request to record is no longer open.';

    public function execute(Session $session, User $user, int $recordingId, ?string $wordingVersion): SessionRecording
    {
        EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $user);

        if ($wordingVersion === null || $wordingVersion !== (string) config('video.recording.consent_wording_version')) {
            throw new RecordingWordingChangedException;
        }

        return DB::transaction(function () use ($session, $user, $recordingId) {
            VideoJoinLock::lockSessionRows($session);

            if (SessionRecordingConsent::sessionHasWithdrawal($session->id)) {
                throw new RecordingNotAllowedException(RecordingNotAllowedException::WITHDRAWN);
            }

            $recording = SessionRecording::query()->where('session_id', $session->id)->whereKey($recordingId)->first();

            if (! $recording || ! $this->isOpen($recording)) {
                throw new VideoException(self::NOT_OPEN, 409);
            }

            // Review L4: in the call, not left or taken out of it.
            if (! $recording->videoSession?->hasActiveParticipant($user)) {
                throw new RecordingNotAllowedException(RecordingNotAllowedException::NOT_IN_CALL);
            }

            if (! SessionRecordingConsent::hasAgreedTo($recording, $user->id)) {
                SessionRecordingConsent::record($session, $user, SessionRecordingConsentDecisionEnum::agree, $recording);
            }

            // The gate has confirmed exactly these two people: the client and a different counsellor.
            $bothAgreed = SessionRecordingConsent::hasAgreedTo($recording, $session->for->addedby->id)
                && SessionRecordingConsent::hasAgreedTo($recording, $session->for->counsellor->user->id);

            $consented = $bothAgreed && SessionRecording::query()
                ->whereKey($recording->id)
                ->where('status', SessionRecordingStatusEnum::consenting->value)
                ->whereNull('consented_at')
                // Review: the same "still open" as above, in the update itself.
                ->whereNull('stop_requested_at')
                ->where('consent_expires_at', '>', now())
                ->update(['consented_at' => now()]) === 1;

            if ($consented) {
                StartSessionRecordingJob::dispatch($recording->id)->afterCommit();
            }

            return $recording->refresh();
        });
    }

    // Consenting with no stop asked for, and either still inside its window or already agreed by both (agreeing
    // again is then a no-op, not an error).
    private function isOpen(SessionRecording $recording): bool
    {
        return $recording->status === SessionRecordingStatusEnum::consenting
            && ! $recording->stop_requested_at
            && ($recording->consented_at || $recording->consent_expires_at?->isFuture());
    }
}
