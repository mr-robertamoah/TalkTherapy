<?php

namespace App\Http\Controllers;

use App\Actions\Report\EnsureAdminCanReviewReportAction;
use App\Actions\Suspension\ApplySuspensionAction;
use App\Actions\Suspension\DecideSuspensionAppealAction;
use App\Actions\Suspension\EnsureCanManageSuspensionAction;
use App\Actions\Suspension\LiftSuspensionAction;
use App\Enums\SuspensionAppealDecisionEnum;
use App\Enums\SuspensionScopeEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Resources\AdminSuspensionResource;
use App\Models\Counsellor;
use App\Models\HelpRequest;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Support\AdminInvolvement;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

// SCRUM-359: applying a suspension from a resolved report, lifting one early, deciding an appeal,
// and the list of suspensions. Every action authorizes before it validates, so someone without
// the right gets the same answer whatever they send.
class AdminSuspensionController extends Controller
{
    // SCRUM-555: the list's `state` filter.
    public const STATES = ['active' => 'in force', 'lifted' => 'lifted', 'appeal' => 'appeal waiting'];

    public function index(Request $request)
    {
        if ($request->user()?->isNotAdmin() ?? true) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        // SCRUM-555: 20 a page with the shared filter bar (AdminListFilters): `state` (in force, lifted early, an appeal
        // waiting), `scope`, the day it was applied, and the search.
        $list = AdminListFilters::fromRequest($request, options: [
            'state' => self::STATES,
            'scope' => AdminListFilters::enumOptions(SuspensionScopeEnum::cases()),
        ], search: true);

        // SCRUM-390: the suspended person's names and username; one the viewer is involved in (shown
        // only as "involved") never matches.
        $search = $list->search;
        $query = Suspension::query()
            // SCRUM-398: never by name for a suspension over an urgent help request -- a match would say who asked.
            ->when($search, fn ($query, $term) => $query->whereHas('user', fn ($query) => AdminSearch::person($query, $term))
                ->whereDoesntHave('report', fn ($query) => $query->where('reportable_type', HelpRequest::class)))
            ->when($list->option('state'), fn ($query, $state) => match ($state) {
                'active' => $query->active(),
                'lifted' => $query->whereNotNull('lifted_at'),
                default => $query->whereNotNull('appealed_at')->whereNull('appeal_decided_at'),
            })
            ->when($list->option('scope'), fn ($query, $scope) => $query->where('scope', $scope))
            ->with([
                'user', 'createdBy', 'liftedBy', 'appealDecidedBy',
                'report.addedby' => fn ($morph) => $morph->morphWith([Counsellor::class => ['user']]),
                'report.reportable' => fn ($morph) => $morph->morphWith([Session::class => ['for'], HelpRequest::class => ['user']]),
            ]);
        $list->whereDateBetween($query, 'created_at');
        // A row the viewer is involved in shows only that it exists and its status (AdminSuspensionResource), so a
        // filter by what it hides (its scope, a waiting appeal) never matches it. Those are left out in SQL before
        // paging (AdminInvolvement: a superset, checked exactly with Suspension::involves()), so pages stay full and
        // the total isn't capped. The free-text search keeps AdminSearch::withoutInvolved() (searchTooMany).
        $query->when(
            $list->option('scope') || $list->option('state') === 'appeal',
            fn ($query) => $query->whereNotIn('suspensions.id', AdminInvolvement::suspensionIds($request->user())),
        );
        $tooMany = $search ? AdminSearch::withoutInvolved($query, $request->user(), fn (Suspension $suspension, $viewer) => $suspension->involves($viewer)) : false;

        $suspensions = $list->paginate($query
            ->orderByRaw('appealed_at is not null and appeal_decided_at is null desc')
            ->orderByRaw('case when appealed_at is not null and appeal_decided_at is null then appealed_at end')
            ->orderByRaw('lifted_at is null desc')
            ->latest('id'));

        return Inertia::render('Admin/Suspensions', [
            'searchTooMany' => $tooMany,
            'suspensions' => $list->toProp(AdminSuspensionResource::collection($suspensions)),
            'canManage' => $request->user()->isSuperAdmin(),
        ]);
    }

    public function apply(Request $request, int $report)
    {
        try {
            $model = Report::find($report);
            EnsureAdminCanReviewReportAction::new()->execute($request->user(), $model);

            $validated = $request->validate([
                'scope' => ['required', Rule::in(SuspensionScopeEnum::values())],
                'duration' => ['required', Rule::in(['7', '30', '90', 'until_lifted'])],
                'public_reason' => ['required', 'string', 'max:2000'],
                'internal_note' => ['nullable', 'string', 'max:2000'],
            ]);

            ApplySuspensionAction::new()->execute(
                $request->user(),
                $model,
                SuspensionScopeEnum::from($validated['scope']),
                $validated['duration'] == 'until_lifted' ? null : (int) $validated['duration'],
                $validated['public_reason'],
                $validated['internal_note'] ?? null,
            );

            return Redirect::back()->with('message', 'Suspension applied.');
        } catch (Throwable $th) {
            return $this->failed($th);
        }
    }

    public function lift(Request $request, int $suspension)
    {
        try {
            $model = Suspension::with('report')->find($suspension);
            EnsureCanManageSuspensionAction::new()->execute($request->user(), $model);

            $validated = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

            LiftSuspensionAction::new()->execute($request->user(), $model, $validated['reason']);

            return Redirect::back()->with('message', 'Suspension lifted.');
        } catch (Throwable $th) {
            return $this->failed($th);
        }
    }

    public function decideAppeal(Request $request, int $suspension)
    {
        try {
            $model = Suspension::with('report')->find($suspension);
            EnsureCanManageSuspensionAction::new()->execute($request->user(), $model);

            $validated = $request->validate([
                'decision' => ['required', Rule::in(SuspensionAppealDecisionEnum::values())],
                'note' => ['required', 'string', 'max:2000'],
            ]);

            DecideSuspensionAppealAction::new()->execute($request->user(), $model, SuspensionAppealDecisionEnum::from($validated['decision']), $validated['note']);

            return Redirect::back()->with('message', 'Appeal decided.');
        } catch (Throwable $th) {
            return $this->failed($th);
        }
    }

    private function failed(Throwable $th)
    {
        if ($th instanceof ValidationException) {
            throw $th;
        }

        return Redirect::back()->withErrors(['alert' => $this->messageFor($th, $this->statusFor($th))]);
    }
}
