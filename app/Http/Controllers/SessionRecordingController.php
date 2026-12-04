<?php

namespace App\Http\Controllers;

use App\Actions\Recording\AgreeToRecordSessionAction;
use App\Actions\Recording\AskToRecordSessionAction;
use App\Actions\Recording\WithdrawSessionRecordingConsentAction;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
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
            $recording = AgreeToRecordSessionAction::new()->execute($this->session($request), $request->user(), (int) $request->route('recordingId'));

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
