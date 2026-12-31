<?php

namespace App\Http\Controllers;

use App\Actions\Request\PreloadRequestListAction;
use App\Actions\SafeguardingException\EnsureCanManageSafeguardingExceptionAction;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Http\Resources\RequestResource;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\Request as ModelsRequest;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminRequestQueue;
use App\Support\AdminSearch;
use Illuminate\Http\Request;
use Inertia\Inertia;

// SCRUM-387: "Requests to resolve" -- one queue of everything waiting on an administrator, of the
// fixed list of types in App\Support\AdminRequestQueue (safeguarding exceptions for super
// administrators only). Rows are the personal Requests list's own (PreloadRequestListAction and
// RequestResource, so their masking and `isRespondent` apply here too); answering goes through
// requests.respond. The `admin` route middleware refuses a non-admin.
class AdminRequestController extends Controller
{
    // SCRUM-555: 20 a page with the shared filter bar (AdminListFilters): `type` (only the types the viewer may see;
    // another is ignored, so the list and the filter shown agree), `status` (pending unless another, or "all", is
    // asked for), the day it was sent (from/to), and the search.
    public function index(Request $request)
    {
        $viewer = $request->user();
        $types = AdminRequestQueue::typesFor($viewer);

        $list = AdminListFilters::fromRequest(
            $request,
            options: ['type' => array_combine($types, array_map(fn (string $type) => AdminRequestQueue::label($type) ?? $type, $types))],
            statuses: RequestStatusEnum::adminFilterChoices(),
            search: true,
            defaults: ['status' => RequestStatusEnum::pending->value],
        );
        $type = $list->option('type');
        $search = $list->search;

        $query = ModelsRequest::query()
            ->awaitingAdmin($viewer, $type ? [$type] : null)
            ->when($list->narrows('status'), fn ($query) => $query->where('status', $list->status))
            // SCRUM-390: who sent it -- a person's names and username, a counsellor's name, an
            // organisation's name. A safeguarding request the viewer is involved in (shown only as
            // "involved") never matches.
            ->when($search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereHasMorph('from', [User::class], fn ($query) => AdminSearch::person($query, $term))
                ->orWhereHasMorph('from', [Counsellor::class], fn ($query) => $query->whereName($term))
                ->orWhereHasMorph('from', [Organization::class], fn ($query) => $query->whereContains('name', $term))));
        $list->whereDateBetween($query, 'requests.created_at');
        $manage = EnsureCanManageSafeguardingExceptionAction::new()->remembering();
        $masks = fn (ModelsRequest $row, User $viewer) => $manage->masksRequestFrom($viewer, $row);

        // SCRUM-555 (security review): a safeguarding request the viewer is involved in shows only as "involved" (no
        // date), so a day range mustn't narrow it to its day either. Left out in SQL before paging: safeguarding
        // requests are few, each checked exactly.
        if (($list->from || $list->to) && in_array(RequestTypeEnum::safeguardingException->value, $types, true)) {
            $masked = (clone $query)->where('requests.type', RequestTypeEnum::safeguardingException->value)->get()
                ->filter(fn (ModelsRequest $row) => $masks($row, $viewer))->pluck('id')->all();
            $query->whereNotIn('requests.id', $masked);
        }

        // SCRUM-587 (M3): so are requests involving the viewer's care (Request::involvesAdmin; their own stay as before,
        // shown in full with a note), shown only as "involved" (RequestResource) -- never found by a search or a day range.
        if ($search || $list->from || $list->to) {
            $query->whereNotIn('requests.id', AdminRequestQueue::involvedIds($query, $viewer, exceptOwn: true));
        }

        $tooMany = $search ? AdminSearch::withoutInvolved($query, $viewer, $masks) : false;

        $requests = $list->paginate($query->latest('id'));

        PreloadRequestListAction::new()->execute($requests);
        // Before the resource collection, which swaps the paginator's models for resources.
        $rows = $this->rows($viewer, $requests->getCollection());

        return Inertia::render('Admin/Requests', [
            'requests' => $list->toProp(RequestResource::collection($requests)),
            'rows' => $rows,
            'searchTooMany' => $tooMany,
            'types' => AdminRequestQueue::optionsFor($viewer),
        ]);
    }

    // What the queue shows beside each row, by request id: when it was answered, and whether it is
    // the viewer's own age verification (which another administrator must review). Who answered it
    // and whether the viewer may are on the row itself (RequestResource).
    private function rows(User $viewer, $requests): array
    {
        return $requests->mapWithKeys(fn (ModelsRequest $row) => [$row->id => [
            'ownAgeVerification' => $row->isOwnAgeVerificationOf($viewer),
            'involved' => RequestResource::masksAsInvolvedAdmin($row, $viewer),
            'respondedAt' => $row->responded_at?->toIso8601String(),
        ]])->all();
    }
}
