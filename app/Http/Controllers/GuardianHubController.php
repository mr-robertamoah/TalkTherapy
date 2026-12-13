<?php

namespace App\Http\Controllers;

use App\Services\RequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;

// SCRUM-524: the guardian hub -- one page for what a guardian does: the requests waiting on their answer as a guardian
// (RequestService::guardianApprovals), their wards' therapies and their guardianships (both loaded by the page from the
// existing ward and guardianship endpoints, so a guardian sees exactly what they saw before, no more). Only the
// signed-in person's own; adults only, like being a guardian (SCRUM-441) -- anyone else is sent home.
class GuardianHubController extends Controller
{
    public const APPROVALS_SHOWN = 10;

    public const NOT_AN_ADULT = 'Only adults can be guardians.';

    public function __invoke(Request $request)
    {
        $user = $request->user();

        if (! $user->isAdult()) {
            return Redirect::route('home')->withErrors(['alert' => self::NOT_AN_ADULT]);
        }

        return Inertia::render('Guardian/Wards', [
            'approvals' => RequestService::new()->guardianApprovals($user, self::APPROVALS_SHOWN),
        ]);
    }
}
