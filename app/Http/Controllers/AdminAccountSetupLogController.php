<?php

namespace App\Http\Controllers;

use App\Enums\AdminAccountSetupEventActionEnum as Event;
use App\Models\AdminAccountSetupEvent;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Http\Request;
use Inertia\Inertia;

// SCRUM-578 (SCRUM-573 M5): the account-setup log -- every account a super administrator created, counsellor they made
// or verified, guardian they linked and invite they sent again (admin_account_setup_events, append-only). Super
// administrators only (a 403 for anyone else: it shows the reasons given about children, like the Read log). 20 a page
// with the shared filter bar: the action, the day (from/to) and a search over the administrator's, the person's and
// the related person's names and usernames. Never the IP address, user agent or email addresses the rows touch.
class AdminAccountSetupLogController extends Controller
{
    public const DELETED = 'a deleted account';

    public function index(Request $request)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $list = AdminListFilters::fromRequest($request, options: ['action' => AdminListFilters::enumOptions(Event::cases())], search: true);

        $query = AdminAccountSetupEvent::query()
            // Only what a row shows of each person, for the whole page at once.
            ->with(['admin', 'subject', 'related'])
            ->when($list->option('action'), fn ($q, $action) => $q->where('action', $action))
            ->when($list->search, function ($q, $term) {
                $people = AdminSearch::person(User::withTrashed()->select('id'), $term);

                $q->where(fn ($q) => $q->whereIn('admin_user_id', $people)
                    ->orWhereIn('subject_user_id', $people)
                    ->orWhereIn('related_user_id', $people));
            })
            // Newest first -- the (created_at, id) index serves this order and the day range (append-only).
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $events = $list->paginate($list->whereDateBetween($query, 'created_at'))
            ->through(fn (AdminAccountSetupEvent $event) => [
                'id' => $event->id,
                'at' => $event->created_at,
                'action' => $event->action->value,
                'actionLabel' => $event->action->label(),
                'tone' => $event->action->tone(),
                'admin' => self::person($event->admin),
                'subject' => self::person($event->subject),
                'related' => $event->related_user_id ? self::person($event->related) : null,
                'relatedLabel' => self::relatedLabel($event->action),
                'reason' => $event->reason,
                // The child's date of birth before and after, only where it was set (a guardian linked).
                'dob' => $event->action === Event::guardianLinked ? [
                    'old' => $event->old_dob?->toDateString(),
                    'new' => $event->new_dob?->toDateString(),
                ] : null,
            ]);

        return Inertia::render('Admin/AccountSetupLog', [
            'events' => $list->toProp($events),
        ]);
    }

    // A closed (soft-deleted) or missing account as a placeholder, as the Read log does.
    /** @return array{name: string, username: ?string} */
    private static function person(?User $user): array
    {
        return $user && ! $user->trashed()
            ? ['name' => $user->name, 'username' => $user->username]
            : ['name' => self::DELETED, 'username' => null];
    }

    // What the related person is to the row's person.
    private static function relatedLabel(Event $action): ?string
    {
        return match ($action) {
            Event::guardianLinked => 'Guardian',
            Event::revocationLifted => 'Revoked by',
            default => null,
        };
    }
}
