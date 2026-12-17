<?php

namespace App\Actions\Help;

use App\Actions\Action;
use App\Enums\HelpRequestStatusEnum;
use App\Enums\SuspensionScopeEnum;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\HelpRequest;
use App\Models\Suspension;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use App\Support\Countries;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;

// SCRUM-33 (TT-4.4b): the administrators' urgent help queue -- every request waiting or in a chat, then
// the last day's closed ones. Each row: the short summary a counsellor sees (never who asked -- that's
// revealed one at a time and logged), plus a suspended account, how long it's waited, the alerts, who
// was rung directly, the counsellor in it. A row the viewer is involved in isn't shown.
// Searched by the counsellor's name (never the person's).
//
// SCRUM-555: and the archive (archive()) -- every ended request the queue no longer shows (ended more than a day ago),
// newest first, 20 a page, filtered by how it ended and the day it was asked (AdminListFilters).
class GetHelpQueueAction extends Action
{
    // How an archived request ended, for the archive's filter.
    public static function archiveStatuses(): array
    {
        return [
            HelpRequestStatusEnum::ended->value => 'ended',
            HelpRequestStatusEnum::expired->value => 'expired',
            HelpRequestStatusEnum::cancelled->value => 'cancelled',
            HelpRequestStatusEnum::closed->value => 'closed by an administrator',
        ];
    }

    public function execute(User $admin, ?string $search = null): array
    {
        $wardIds = $this->wardIds($admin);

        $query = HelpRequest::query()
            ->where(fn ($query) => $query
                ->whereIn('status', [HelpRequestStatusEnum::waiting->value, HelpRequestStatusEnum::connected->value])
                // TT-4.4c (QA): by when it ended -- a later change (an invitation, the retention sweep) mustn't
                // bring an old request back into "the last day".
                ->orWhere('ended_at', '>=', now()->subDay()))
            ->when($search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereHas('counsellor', fn ($query) => $query->whereName($term))))
            ->with(['user', 'counsellor.user', 'pulledCounsellor.user'])
            ->orderByRaw('case status when ? then 0 when ? then 1 else 2 end', [HelpRequestStatusEnum::waiting->value, HelpRequestStatusEnum::connected->value])
            // SCRUM-395: among the waiting, the ones nobody was rung for first.
            ->orderByRaw('case when ring_skipped_at is null then 1 else 0 end')
            ->latest('id')
            ->limit(100);

        $tooMany = $search ? AdminSearch::withoutInvolved($query, $admin, fn (HelpRequest $row, User $viewer) => $row->involvesAdmin($viewer, $wardIds)) : false;

        // A request the viewer is involved in isn't shown at all (security review): even "you're involved"
        // would tell a guardian their ward asked.
        $requests = $query->get()->reject(fn (HelpRequest $request) => $request->involvesAdmin($admin, $wardIds));

        // TT-4.4c: which counsellors of ended chats are suspended -- one query for "Invite", not one a row.
        $endedCounsellorUserIds = $requests->where('status', HelpRequestStatusEnum::ended)->pluck('counsellor.user_id')->filter()->unique()->values();
        $suspendedCounsellorUserIds = $endedCounsellorUserIds->isEmpty() ? [] : Suspension::query()->active()
            ->covering(SuspensionScopeEnum::counsellor)->whereIn('user_id', $endedCounsellorUserIds)->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        $rows = $requests->map(fn (HelpRequest $request) => $this->row($request, $suspendedCounsellorUserIds));

        return [
            'requests' => $rows->values()->all(),
            'onCall' => Counsellor::query()->availableForUrgentHelp()->count(),
            'searchTooMany' => $tooMany,
        ];
    }

    // SCRUM-555: the requests the queue above no longer lists -- not waiting or connected, and ended more than a day ago
    // (or with no end recorded) -- newest first. A request the viewer is involved in is left out in SQL, before paging,
    // so it is neither shown nor counted: an ended request involves them only through who asked (them or a ward) or
    // its counsellors (HelpRequest::involvesAdmin(); "on call while it waits" can't apply any more). Each row on the
    // page is checked once more. Searched by the counsellor's name, as the queue is.
    public function archive(User $admin, AdminListFilters $list, ?string $search = null): LengthAwarePaginator
    {
        $wardIds = $this->wardIds($admin);
        $people = [...$wardIds, (int) $admin->id];
        $counsellorIds = Counsellor::withTrashed()->where('user_id', $admin->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $notTheirs = fn (string $column) => fn ($query) => $query->whereNull($column)->orWhereNotIn($column, $counsellorIds);

        $query = HelpRequest::query()
            ->whereIn('status', array_keys(self::archiveStatuses()))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', now()->subDay()))
            ->whereNotIn('user_id', $people)
            ->where($notTheirs('counsellor_id'))
            ->where($notTheirs('pulled_counsellor_id'))
            ->when($list->status, fn ($query, $status) => $query->where('status', $status))
            ->when($search, fn ($query, $term) => $query->whereHas('counsellor', fn ($query) => $query->whereName($term)))
            ->with(['user', 'counsellor.user', 'pulledCounsellor.user'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $page = $list->paginate($list->whereDateBetween($query, 'created_at'));
        // "Invite" is offered only on the live queue's ended chats (TT-4.4c), so no suspension lookup here.
        $page->setCollection($page->getCollection()
            ->reject(fn (HelpRequest $request) => $request->involvesAdmin($admin, $wardIds))
            // Data minimisation (review): the person's note and the closing note stay on the live queue's last day.
            ->map(fn (HelpRequest $request) => Arr::except($this->row($request, null), ['note', 'closedNote']))
            ->values());

        return $page;
    }

    /** @return array<int, int> */
    private function wardIds(User $admin): array
    {
        return Guardianship::query()->where('guardian_id', $admin->id)->pluck('ward_id')->map(fn ($id) => (int) $id)->all();
    }

    // $suspendedCounsellorUserIds: null for the archive, which offers no "Invite" (nor asks what it needs).
    private function row(HelpRequest $request, ?array $suspendedCounsellorUserIds): array
    {
        $person = $request->user;

        return [
            'id' => $request->id,
            'status' => $request->status->value,
            'createdAt' => $request->created_at?->toIso8601String(),
            'name' => $request->personLabel(),
            'anonymous' => $request->anonymous,
            'isMinor' => $request->was_minor,
            'suspendedAccount' => $request->was_suspended,
            'country' => Countries::nameOf($request->country_code),
            'note' => $request->note,
            'acceptedAt' => $request->accepted_at?->toIso8601String(),
            'endedAt' => $request->ended_at?->toIso8601String(),
            'endedBy' => $request->ended_by,
            'escalatedAt' => $request->escalated_at?->toIso8601String(),
            'escalatedAgainAt' => $request->escalated_again_at?->toIso8601String(),
            // SCRUM-395: the ring cap skipped its automatic ring -- nobody has been rung for it.
            'ringSkipped' => $request->ring_skipped_at !== null,
            'counsellor' => $request->counsellor?->getName(),
            'pulledCounsellor' => $request->pulledCounsellor?->getName(),
            'closedNote' => $request->closed_note,
            // TT-4.4c: invited to a regular therapy with the counsellor -- or, for an ended chat, could be.
            'invitedAt' => $request->invited_at?->toIso8601String(),
            'canInvite' => $suspendedCounsellorUserIds !== null && $request->canInviteToTherapy($suspendedCounsellorUserIds),
        ];
    }
}
