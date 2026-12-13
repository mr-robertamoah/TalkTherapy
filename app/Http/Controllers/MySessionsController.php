<?php

namespace App\Http\Controllers;

use App\Actions\Session\GetClientUpcomingSessionsAction;
use App\Http\Resources\ClientSessionResource;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

// SCRUM-524: "My sessions" -- the signed-in person's own upcoming sessions as a client, across all their therapies and
// groups (GetClientUpcomingSessionsAction). Read-only; no user in the route, so nobody else's can be asked for.
class MySessionsController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $sessions = GetClientUpcomingSessionsAction::new()->execute($request->user());

        return Inertia::render('Sessions/Mine', [
            'sessions' => [
                'total' => $sessions['total'],
                'items' => ClientSessionResource::collection($sessions['items'])->resolve(),
            ],
        ]);
    }
}
