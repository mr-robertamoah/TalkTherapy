<?php

namespace App\Http\Controllers;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\Contact\TransitionContactStatusAction;
use App\Enums\ContactStatusEnum;
use App\Enums\ContactTypeEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\AdminContentAccess;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

// SCRUM-580 (SCRUM-560 M2): the support inbox -- "Contact us" messages, for every administrator (the user's decision).
// The list never carries a message's words; opening one is recorded in the read log (AdminContentAccess
// CONTACT_MESSAGE, owned by the sender), and the sender sees that on "What we hold about you" (YourDataScope).
class AdminSupportMessageController extends Controller
{
    public function index(Request $request)
    {
        if ($request->user()?->isNotAdmin() ?? true) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $list = AdminListFilters::fromRequest(
            $request,
            options: ['type' => AdminListFilters::enumOptions(ContactTypeEnum::cases())],
            statuses: AdminListFilters::enumOptions(ContactStatusEnum::cases()),
            search: true,
        );

        $query = Contact::query()
            ->with(['addedby' => fn ($morphTo) => $morphTo->morphWith([Counsellor::class => ['user']])])
            ->when($list->status, fn ($q, $status) => $q->where('status', $status))
            ->when($list->option('type'), fn ($q, $type) => $q->where('type', $type))
            ->when($list->search, fn ($q, $term) => $this->search($q, $term));

        $list->whereDateBetween($query, 'created_at');
        $this->order($query);

        $messages = $list->paginate($query)->through(fn (Contact $contact) => [
            'id' => $contact->id,
            'reference' => $contact->reference,
            'type' => $contact->type,
            'typeLabel' => $contact->typeLabel(),
            'sender' => $this->sender($contact),
            'status' => $contact->status->value,
            'createdAt' => $contact->created_at,
        ]);

        return Inertia::render('Admin/SupportMessages', [
            'messages' => $list->toProp($messages),
        ]);
    }

    public function show(Request $request, int $contact)
    {
        if ($request->user()?->isNotAdmin() ?? true) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $model = Contact::query()->with([
            'addedby' => fn ($morphTo) => $morphTo->morphWith([Counsellor::class => ['user']]),
            'about' => fn ($morphTo) => $morphTo->morphWith([Session::class => ['for']]),
            'handledBy',
            'events.user',
        ])->find($contact);

        if (! $model) {
            return Redirect::route('administrator.support_messages')->with('message', 'That support message no longer exists.');
        }

        // Every opening, after the check above; never for the list.
        RecordAdminContentReadAction::new()->execute($request->user(), AdminContentAccess::CONTACT_MESSAGE, $model, owner: $model->senderUser());

        return Inertia::render('Admin/SupportMessage', [
            'message' => [
                'id' => $model->id,
                'reference' => $model->reference,
                'type' => $model->type,
                'typeLabel' => $model->typeLabel(),
                'status' => $model->status->value,
                'content' => $model->content,
                'organisation' => $model->organisation,
                'sender' => $this->sender($model, detailed: true),
                'about' => $this->about($model),
                'createdAt' => $model->created_at,
                'handledAt' => $model->handled_at,
                'handledBy' => $model->handled_by ? ($model->handledBy?->name ?? 'a deleted account') : null,
                'events' => $model->events->map(fn (ContactEvent $event) => [
                    'id' => $event->id,
                    'event' => $event->event,
                    'by' => $event->user?->name ?? 'a deleted account',
                    'at' => $event->created_at,
                ])->all(),
            ],
        ]);
    }

    public function transition(Request $request, int $contact)
    {
        if ($request->user()?->isNotAdmin() ?? true) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::enum(ContactStatusEnum::class)],
        ]);

        try {
            TransitionContactStatusAction::new()->execute($request->user(), Contact::find($contact), ContactStatusEnum::from($validated['status']));

            return Redirect::back()->with('message', $validated['status'] === ContactStatusEnum::handled->value ? 'Marked handled.' : 'Reopened.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $th) {
            return Redirect::back()->withErrors(['alert' => $this->messageFor($th, $this->statusFor($th))]);
        }
    }

    // The sender's name, email or organisation as a guest gave them; an account's names, username or email; or the
    // message's reference (SUP-000123, #123, 123).
    private function search(Builder $query, string $term): Builder
    {
        $id = Contact::idFromReference($term);

        return $query->where(fn (Builder $q) => $q
            ->whereContains(['name', 'email', 'organisation'], $term)
            ->orWhereHasMorph('addedby', [User::class], fn (Builder $people) => AdminSearch::person($people, $term, withEmail: true))
            ->orWhereHasMorph('addedby', [Counsellor::class], fn (Builder $counsellors) => $counsellors->whereHas('user', fn (Builder $people) => AdminSearch::person($people, $term, withEmail: true)))
            ->when($id, fn (Builder $q, int $id) => $q->orWhere('id', $id)));
    }

    // Open "Problem using TalkTherapy" messages first, then the other open ones, oldest first; then handled ones, newest
    // first. Plain CASEs, so it reads the same on MySQL and SQLite.
    private function order(Builder $query): void
    {
        $open = ContactStatusEnum::open->value;

        $query
            ->orderByRaw('case when status = ? and type = ? then 0 when status = ? then 1 else 2 end', [$open, ContactTypeEnum::help->value, $open])
            ->orderByRaw('case when status = ? then created_at end asc', [$open])
            ->orderByRaw('case when status = ? then id end asc', [$open])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private function sender(Contact $contact, bool $detailed = false): array
    {
        $user = $contact->senderUser();

        if (! $contact->addedby_type) {
            return [
                'kind' => 'guest',
                'name' => $contact->name ?? 'a guest',
                ...($detailed ? ['email' => $contact->email] : []),
            ];
        }

        if (! $user || $user->anonymised_at) {
            return ['kind' => 'account', 'name' => 'a closed account', 'username' => null, ...($detailed ? ['email' => null, 'id' => null] : [])];
        }

        return [
            'kind' => 'account',
            'name' => $user->name,
            'username' => $user->username,
            'asCounsellor' => $contact->addedby instanceof Counsellor,
            ...($detailed ? ['email' => $user->email, 'id' => $user->id, 'closed' => $user->trashed()] : []),
        ];
    }

    // What the message is about, by kind and number only -- a private therapy's name isn't shown to administrators
    // (the therapies list doesn't either).
    private function about(Contact $contact): ?array
    {
        if (! $contact->about_type) {
            return null;
        }

        $about = $contact->about;

        return ['label' => match (true) {
            $about instanceof Session => "Session #{$about->id}".($about->for instanceof GroupTherapy ? " in group therapy #{$about->for_id}" : " in therapy #{$about->for_id}"),
            $about instanceof GroupTherapy => "Group therapy #{$about->id}",
            $about instanceof Therapy => "Therapy #{$about->id}",
            default => 'Something since deleted',
        }];
    }
}
