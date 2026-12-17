<?php

namespace App\Actions\Safety;

use App\Actions\Action;
use App\Enums\SafetyFlagStatusEnum;
use App\Enums\SafetyFlagUrgencyEnum;
use App\Models\GroupTherapy;
use App\Models\SafetyFlag;
use App\Models\SafetyFlagEvent;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminInvolvement;
use App\Support\AdminListFilters;
use App\Support\Countries;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Pagination\LengthAwarePaginator;
use InvalidArgumentException;

// SCRUM-32: the administrators' safety alerts -- open and acknowledged first (the most urgent, then the
// oldest), then the rest. Never a name, the reason, the therapy or the counsellor: those are for the
// handling administrator, through RevealSafetyFlagAction. One the viewer is involved in isn't shown at
// all (nor counted), and there is deliberately no search by person: a name match would tell them who.
//
// SCRUM-555: two lists. The live queue (execute(): the default view, OPEN or ACKNOWLEDGED -- refreshed on each ping,
// unchanged). The closed ones (closed(): WITHDRAWN or RESOLVED) are paged, 20 a page, newest first, filtered by the
// day raised and urgency (AdminListFilters) -- they were the newest LIMIT, silently.
class GetSafetyFlagsAction extends Action
{
    private const LIMIT = 200;

    // The statuses listed in pages, not in the live queue.
    public const CLOSED = [SafetyFlagStatusEnum::withdrawn, SafetyFlagStatusEnum::resolved];

    public static function isClosed(?SafetyFlagStatusEnum $status): bool
    {
        return in_array($status, self::CLOSED, true);
    }

    // The live queue. A closed status isn't listed here (closed() pages those): asked for one, it lists the default.
    public function execute(User $admin, ?string $status = null): array
    {
        $wardIds = $admin->wardIds();
        $status = SafetyFlagStatusEnum::tryFrom((string) $status);
        $status = self::isClosed($status) ? null : $status;

        $flags = self::withInvolvement(SafetyFlag::query())
            ->with(['handler', 'events.actor'])
            // By default everything that still needs someone -- a flag withdrawn after it was taken on included.
            ->when($status, fn ($query) => $query->where('status', $status->value), fn ($query) => $query->whereUnresolved())
            // Open before handled, the most urgent and then the oldest first.
            ->orderByRaw('case status when ? then 0 when ? then 1 else 2 end', [SafetyFlagStatusEnum::open->value, SafetyFlagStatusEnum::acknowledged->value])
            ->orderByRaw('case urgency when ? then 0 when ? then 1 else 2 end', [SafetyFlagUrgencyEnum::imminent->value, SafetyFlagUrgencyEnum::urgent->value])
            ->oldest('id')
            ->limit(self::LIMIT)
            ->get()
            ->reject(fn (SafetyFlag $flag) => $flag->involvesAdmin($admin, $wardIds));

        return [
            'flags' => $flags->map(fn (SafetyFlag $flag) => $this->row($flag, $admin))->values()->all(),
        ];
    }

    // SCRUM-555: the withdrawn or resolved flags, a page at a time, newest first. A flag the viewer is involved in is
    // still neither shown nor counted: the ones they might be involved in are found in SQL (involvementCandidates(),
    // a superset of SafetyFlag::involvesAdmin()), checked exactly, and left out of the query before it is paged -- so
    // every page is full and the total says nothing. Each row on the page is checked once more.
    public function closed(User $admin, SafetyFlagStatusEnum $status, AdminListFilters $list): LengthAwarePaginator
    {
        if ($admin->isNotAdmin()) {
            throw new AuthorizationException('You are not authorized to list safety alerts.');
        }

        if (! self::isClosed($status)) {
            throw new InvalidArgumentException('Only a closed status is paged.');
        }

        $wardIds = $admin->wardIds();
        $involved = self::withInvolvement($this->involvementCandidates($admin))->get()
            ->filter(fn (SafetyFlag $flag) => $flag->involvesAdmin($admin, $wardIds))
            ->pluck('id')->all();

        $query = self::withInvolvement(SafetyFlag::query())
            ->with(['handler', 'events.actor'])
            ->where('status', $status->value)
            ->whereNotIn('id', $involved)
            ->when($list->option('urgency'), fn ($query, $urgency) => $query->where('urgency', $urgency))
            // The (status, created_at) index serves the status, the days and the order.
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $page = $list->paginate($list->whereDateBetween($query, 'created_at'));

        return $page->setCollection($page->getCollection()
            ->reject(fn (SafetyFlag $flag) => $flag->involvesAdmin($admin, $wardIds))
            ->map(fn (SafetyFlag $flag) => $this->row($flag, $admin))
            ->values());
    }

    // Every flag $admin could be involved in (SafetyFlag::involvesAdmin(), TherapyTrait::involvesInOversight()): about
    // them or a ward, raised by one of their counsellor profiles, or on a therapy or group that they, a ward or their
    // counsellor profile created, counsels or belongs to (AdminInvolvement). A superset: each is then checked exactly.
    private function involvementCandidates(User $admin): Builder
    {
        return SafetyFlag::query()->where(fn ($query) => $query
            ->whereIn('client_user_id', AdminInvolvement::people($admin))
            ->orWhereIn('counsellor_id', AdminInvolvement::counsellorIds($admin))
            ->orWhere(fn ($query) => $query->where('flaggable_type', Therapy::class)->whereIn('flaggable_id', AdminInvolvement::therapyIds($admin)))
            ->orWhere(fn ($query) => $query->where('flaggable_type', GroupTherapy::class)->whereIn('flaggable_id', AdminInvolvement::groupIds($admin))));
    }

    // For the badge: open flags nobody has acknowledged, that this administrator isn't involved in.
    public function countOpenFor(User $admin): int
    {
        $open = self::withInvolvement(SafetyFlag::query())->where('status', SafetyFlagStatusEnum::open->value)->get();
        if ($open->isEmpty()) {
            return 0;
        }

        $wardIds = $admin->wardIds();

        return $open->reject(fn (SafetyFlag $flag) => $flag->involvesAdmin($admin, $wardIds))->count();
    }

    private function row(SafetyFlag $flag, User $admin): array
    {
        return [
            // The public id, never the sequential one (security review).
            'id' => $flag->public_id,
            'urgency' => $flag->urgency->value,
            'urgencyLabel' => $flag->urgency->label(),
            'status' => $flag->status->value,
            'kind' => $flag->kind->label(),
            'createdAt' => $flag->created_at?->toIso8601String(),
            'acknowledgedAt' => $flag->acknowledged_at?->toIso8601String(),
            'wasMinor' => $flag->was_minor,
            'hadGuardian' => $flag->had_guardian,
            'anonymous' => $flag->anonymous,
            'country' => Countries::nameOf($flag->country_code),
            'handler' => $flag->handler ? ['id' => $flag->handler->id, 'name' => $flag->handler->name] : null,
            'isMine' => $flag->isHandledBy($admin),
            // TT-4.3b: the outcome's category (not its note), and the history -- what happened and when,
            // never what was written. The counsellor isn't named.
            'outcome' => $flag->outcome?->label(),
            // TT-4.3c: where the person's and the guardians' notices stand (no reasons), and when a waiting
            // one goes out on its own.
            'notices' => [
                'client' => $flag->client_notice_state->value,
                'clientLabel' => $flag->noticeLabel('client_notice_state'),
                'guardians' => $flag->guardian_notice_state->value,
                'guardiansLabel' => $flag->noticeLabel('guardian_notice_state'),
                'dueAt' => $flag->noticesDueAt()?->toIso8601String(),
            ],
            'history' => $flag->events->map(fn (SafetyFlagEvent $event) => [
                'label' => $event->label(),
                'by' => $event->shownBy(),
                'at' => $event->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    // For a super administrator handing one on. Every administrator whose account isn't suspended:
    // leaving out the involved ones would tell them who those are (ReassignSafetyFlagAction refuses them
    // with the same answer as any other).
    /** @return array<int, array{id: int, name: string}> */
    public function admins(): array
    {
        return User::query()->whereAdmin()->orderBy('firstName')->limit(200)->get()
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])->all();
    }

    // What involvesAdmin() reads, loaded with the flags rather than once a row (architect review).
    private static function withInvolvement($query)
    {
        return $query->with(['counsellor', 'flaggable' => fn (MorphTo $morphTo) => $morphTo->morphWith([
            Therapy::class => ['addedby', 'counsellor'],
            GroupTherapy::class => ['addedby', 'counsellors'],
        ])]);
    }
}
