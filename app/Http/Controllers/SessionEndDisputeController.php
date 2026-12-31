<?php

namespace App\Http\Controllers;

use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Actions\SessionEnd\DisputeSessionEndAction;
use App\Exceptions\SessionException;
use App\Http\Resources\SessionResource;
use App\Models\Session;
use Illuminate\Http\Request;
use Throwable;

// SCRUM-558 (M5): "Something's wrong with this session" (DisputeSessionEndAction). A missing session gets the same
// refusal as one the caller isn't in.
class SessionEndDisputeController extends Controller
{
    public function store(Request $request)
    {
        try {
            $session = Session::query()->find($request->route('sessionId'))
                ?? throw new SessionException(__('sessions.dispute.errors.not_allowed'), 422);

            DisputeSessionEndAction::new()->execute($request->user(), $session, $request->input('reason'));

            return $this->successResponse($request, [
                'message' => __('sessions.dispute.sent'),
                'session' => new SessionResource(GetGatedSessionIdsForViewerAction::new()->markOne($session->fresh(), $request->user())),
            ]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
