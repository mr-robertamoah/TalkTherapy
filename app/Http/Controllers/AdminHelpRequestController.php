<?php

namespace App\Http\Controllers;

use App\Actions\Help\CloseHelpRequestByAdminAction;
use App\Actions\Help\GetCounsellorsForHelpRequestAction;
use App\Actions\Help\GetHelpQueueAction;
use App\Actions\Help\InviteHelpRequesterToTherapyAction;
use App\Actions\Help\RevealHelpRequesterAction;
use App\Actions\Help\RingCounsellorForHelpRequestAction;
use App\Actions\Help\RingHelpRequestAgainAction;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\Counsellor;
use App\Models\HelpRequest;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use App\Support\FailureResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

// SCRUM-33 (TT-4.4b): the administrators' urgent help queue. Administrators coordinate -- ring again,
// ring one counsellor, close -- and never chat or read a chat from here.
class AdminHelpRequestController extends Controller
{
    public function index(Request $request)
    {
        if ($request->user()?->isNotAdmin() ?? true) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $search = AdminSearch::term($request);
        // SCRUM-555: the archive of older requests, paged under the live queue (archive_page, archive_status,
        // archive_from, archive_to -- the day asked). The page's search applies to both.
        $archive = AdminListFilters::fromRequest($request, 'archive', statuses: GetHelpQueueAction::archiveStatuses());

        // The live queue, read once and only when asked for (paging the archive reloads just `archive`).
        $live = null;
        $queue = function (string $key) use (&$live, $request, $search) {
            $live ??= GetHelpQueueAction::new()->execute($request->user(), $search);

            return $live[$key];
        };

        return Inertia::render('Admin/HelpRequests', [
            'requests' => fn () => $queue('requests'),
            'onCall' => fn () => $queue('onCall'),
            'searchTooMany' => fn () => $queue('searchTooMany'),
            'archive' => fn () => $archive->toProp(GetHelpQueueAction::new()->archive($request->user(), $archive, $search)),
            'search' => $search ?? '',
            'expireAfterMinutes' => (int) config('help.expire_after_minutes'),
        ]);
    }

    // The queue again, for the page's live refresh.
    public function queue(Request $request)
    {
        if ($request->user()?->isNotAdmin() ?? true) {
            return response()->json(['message' => EnsureUserIsAdmin::MESSAGE], 403);
        }

        return response()->json(GetHelpQueueAction::new()->execute($request->user(), AdminSearch::term($request)));
    }

    public function ringAgain(Request $request, int $helpRequest)
    {
        try {
            $rung = RingHelpRequestAgainAction::new()->execute($request->user(), HelpRequest::query()->find($helpRequest));

            return response()->json(['rung' => $rung]);
        } catch (Throwable $th) {
            return FailureResponse::json($th);
        }
    }

    public function ringCounsellor(Request $request, int $helpRequest)
    {
        try {
            RingCounsellorForHelpRequestAction::new()->execute(
                $request->user(),
                HelpRequest::query()->find($helpRequest),
                is_numeric($request->input('counsellorId')) ? Counsellor::query()->find((int) $request->input('counsellorId')) : null,
            );

            return response()->json(['status' => true]);
        } catch (Throwable $th) {
            return FailureResponse::json($th);
        }
    }

    public function close(Request $request, int $helpRequest)
    {
        $request->validate(['note' => ['nullable', 'string', 'max:300']]);

        try {
            CloseHelpRequestByAdminAction::new()->execute($request->user(), HelpRequest::query()->find($helpRequest), $request->input('note'));

            return response()->json(['status' => true]);
        } catch (Throwable $th) {
            return FailureResponse::json($th);
        }
    }

    public function reveal(Request $request, int $helpRequest)
    {
        try {
            return response()->json(RevealHelpRequesterAction::new()->execute($request->user(), HelpRequest::query()->find($helpRequest)));
        } catch (Throwable $th) {
            return FailureResponse::json($th);
        }
    }

    // TT-4.4c: invite the person to a regular therapy with the counsellor they spoke with (an ended chat).
    public function invite(Request $request, int $helpRequest)
    {
        try {
            InviteHelpRequesterToTherapyAction::new()->execute($request->user(), HelpRequest::query()->find($helpRequest), asAdmin: true);

            return response()->json(['status' => true]);
        } catch (Throwable $th) {
            return FailureResponse::json($th);
        }
    }

    public function counsellors(Request $request, int $helpRequest)
    {
        try {
            $search = is_string($request->query('search')) ? mb_substr(trim($request->query('search')), 0, 100) : null;

            return response()->json(['counsellors' => GetCounsellorsForHelpRequestAction::new()->execute(
                $request->user(), HelpRequest::query()->find($helpRequest), $search ?: null,
            )]);
        } catch (Throwable $th) {
            return FailureResponse::json($th);
        }
    }
}
