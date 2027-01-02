<?php

namespace App\Http\Controllers;

use App\Actions\Guardianship\GetWardPayablesAction;
use App\Http\Requests\ShowWardPayablesRequest;
use App\Http\Resources\WardPayableResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;

// SCRUM-622 (SCRUM-593 M4): what a guardian can pay for on their minor ward's behalf, for the Guardian Hub's pay cards
// (ShowWardPayablesRequest decides who may ask; GetWardPayablesAction what is listed; WardPayableResource what a card
// shows). Paying goes through the usual transactions.initiate.* routes with `wardId`.
class WardPayablesController extends Controller
{
    // Wrapped in `data` explicitly: a resource collection's own wrapping depends on JsonResource's static flag, which the
    // shared Inertia props turn off (HandleInertiaRequestsV2's UserResource::withoutWrapping()).
    public function __invoke(ShowWardPayablesRequest $request, User $ward): JsonResponse
    {
        return response()->json([
            'data' => WardPayableResource::collection(GetWardPayablesAction::new()->execute($request->user(), $ward)),
        ]);
    }
}
