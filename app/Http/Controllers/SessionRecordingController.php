<?php

namespace App\Http\Controllers;

use App\Actions\Recording\AgreeToRecordSessionAction;
use App\Actions\Recording\AskToRecordSessionAction;
use App\Actions\Recording\GetSessionRecordingStateAction;
use App\Actions\Recording\WithdrawSessionRecordingConsentAction;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\VideoException;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Support\FailureResponse;
use Illuminate\Http\Request;
use Throwable;

// SCRUM-491 (TT-3.4d): asking to record a session's video call, agreeing, and withdrawing. Each acts as
// $request->user() only, and an unknown session gets the same generic denial as someone who isn't in a real one (the
// video convention, SCRUM-380). Every answer about a recording is the session's public status
// (SessionRecordingStatusEnum::publicStatus()) -- never who asked, agreed or withdrew. There is deliberately no
// decline endpoint: not agreeing is the decline, and it ends like no answer at the request's expiry.
class SessionRecordingController extends Controller
{
    public function ask(Request $request)
    {
        try {
            $recording = AskToRecordSessionAction::new()->execute($this->session($request), $request->user());

            return response()->json([
                'recordingId' => $recording->id,
                'status' => SessionRecording::publicStatusForSession($recording->session_id),
                'wordingVersion' => config('video.recording.consent_wording_version'),
            ]);
        } catch (Throwable $th) {
            return $this->failure($th);
        }
    }

    public function agree(Request $request)
    {
        try {
            // SCRUM-492 (security review M2): the wording version the person was shown, checked against the current one.
            $wordingVersion = $request->input('wordingVersion');
            $recording = AgreeToRecordSessionAction::new()->execute($this->session($request), $request->user(), (int) $request->route('recordingId'), is_string($wordingVersion) ? $wordingVersion : null);

            return response()->json(['status' => SessionRecording::publicStatusForSession($recording->session_id)]);
        } catch (Throwable $th) {
            return $this->failure($th);
        }
    }

    public function withdraw(Request $request)
    {
        try {
            // Security review H1/M2: a deleted session too -- withdrawal stays reachable for the people recorded in it.
            WithdrawSessionRecordingConsentAction::new()->execute($session = $this->session($request, withTrashed: true), $request->user());

            return response()->json(['status' => SessionRecording::publicStatusForSession($session->id)]);
        } catch (Throwable $th) {
            return $this->failure($th);
        }
    }

    // SCRUM-493 (TT-3.4f): a participant deletes the session's recording -- the therapy page's and "What we hold about
    // you"'s Delete, for any of their sessions (a deleted therapy's or session's too), whatever the recording toggle
    // says. It is a withdrawal (decision-log SCRUM-493): it records the person's withdraw answer -- so recording can't be
    // asked for again in that session -- and follows the complaint rule (only the client's deletes at once under an open
    // complaint), with the reason participant_request.
    public function destroy(Request $request)
    {
        try {
            $session = $this->session($request, withTrashed: true);
            $withdraw = WithdrawSessionRecordingConsentAction::new();

            if (! $withdraw->mayWithdraw($session, $request->user())) {
                throw new VideoException(EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN, 422);
            }

            // Review R17: nothing left to delete -- no withdraw answer is written for it.
            if (SessionRecording::query()->where('session_id', $session->id)->where('status', '!=', SessionRecordingStatusEnum::deleted->value)->exists()) {
                $withdraw->execute($session, $request->user(), SessionRecordingDeletionReasonEnum::participant_request);
            }

            return response()->json(['status' => SessionRecording::publicStatusForSession($session->id)]);
        } catch (Throwable $th) {
            return $this->failure($th);
        }
    }

    // SCRUM-492 (TT-3.4e): the join payload's `recording` state again (GetSessionRecordingStateAction), for the call
    // panel to refresh after a recording-changed broadcast -- which carries only the status and version, not the
    // request a person may now be asked to agree to. The video gate first (an unknown session or a non-participant gets
    // its generic denial), then only for someone in the session's open call, as agreeing requires.
    public function state(Request $request)
    {
        try {
            $session = $this->session($request);
            EnsureVideoIsAvailableForSessionAction::new()->execute($session, $user = $request->user());

            $videoSession = $session->videoSessions()->whereNull('ended_at')->first();

            // Not in the call (any more -- e.g. the panel's refresh after the call ended): the idle state, not a 422.
            // The video gate above already limits this to the session's participants; nothing to act on is included.
            if (! $videoSession?->hasActiveParticipant($user)) {
                return response()->json(GetSessionRecordingStateAction::idle($session));
            }

            return response()->json(GetSessionRecordingStateAction::new()->execute($session, $user, $videoSession));
        } catch (Throwable $th) {
            return $this->failure($th);
        }
    }

    // $request->route('sessionId'), never the body (SessionController's convention, SCRUM-116).
    private function session(Request $request, bool $withTrashed = false): Session
    {
        return Session::query()->when($withTrashed, fn ($query) => $query->withTrashed())->find($request->route('sessionId'))
            ?? throw new VideoException(EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN, 422);
    }

    private function failure(Throwable $th)
    {
        $status = $this->statusFor($th);

        // Review L5: an unexpected failure is reported, not just answered with the generic message.
        if ($status === 500) {
            report($th);
        }

        return response()->json(FailureResponse::withCode(['message' => $this->messageFor($th, $status)], $th), $status);
    }
}
