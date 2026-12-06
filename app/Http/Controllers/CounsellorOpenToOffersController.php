<?php

namespace App\Http\Controllers;

use App\Actions\Therapy\GetTherapiesOpenToOffersAction;
use App\Exceptions\CounsellorException;
use App\Http\Resources\TherapyOfferPreviewResource;
use App\Support\PreferenceRanking;
use Illuminate\Http\Request;
use Throwable;

// SCRUM-501 (TT-4.43c): the private therapies a counsellor may offer to help, a page at a time (the dashboard's "Open to
// offers" section loads more from here). Only for a counsellor who may take on clients now (verified, not suspended);
// anyone else gets one refusal, whatever the reason.
class CounsellorOpenToOffersController extends Controller
{
    public function __invoke(Request $request)
    {
        try {
            $counsellor = $request->user()->counsellor;

            if (! $counsellor?->mayTakeOnClients()) {
                throw new CounsellorException(GetTherapiesOpenToOffersAction::NOT_AVAILABLE, 403);
            }

            return TherapyOfferPreviewResource::collection(
                GetTherapiesOpenToOffersAction::new()->execute($counsellor, $request->user(), PreferenceRanking::seed($request->query('seed')))
            );
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
