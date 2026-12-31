<?php

namespace App\Http\Controllers;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\Contact\ReplyToContactAction;
use App\Actions\Contact\TransitionContactStatusAction;
use App\Enums\ContactStatusEnum;
use App\Enums\ContactTypeEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Requests\ReplyToContactRequest;
use App\Models\AdminContentAccess;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\ContactReplyNotification;
use App\Support\AdminInvolvement;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Throwable;

// SCRUM-580 (SCRUM-560 M2): the support inbox -- "Contact us" messages, for every administrator (the user's decision).
// The list never carries a message's words; opening one is recorded in the read log (AdminContentAccess
// CONTACT_MESSAGE, owned by the sender), and the sender sees that on "What we hold about you" (YourDataScope).
class AdminSupportMessageController extends Controller
{
    // Flashed by transition() and reply() (and a refused reply, ReplyToContactRequest) for the page they send the
    // administrator back to (see show()).
    public const AFTER_STATUS_CHANGE = 'supportMessageStatusChanged';

    public const GONE = 'That support message no longer exists.';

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

        // SCRUM-587 (M3): a message involving the viewer (Contact::involvesAdmin) shows only that it exists -- so a search,
        // a type or a day range never finds it by what it hides: left out before paging.
        if ($list->search || $list->option('type') || $list->from || $list->to) {
            $query->whereNotIn('contacts.id', $this->involvedIds($query, $request->user()));
        }

        $list->whereDateBetween($query, 'created_at');
        $this->order($query);

        $viewer = $request->user();
        $messages = $list->paginate($query)->through(fn (Contact $contact) => $contact->involvesAdmin($viewer) ? [
            'id' => $contact->id,
            'involved' => true,
            'status' => $contact->status->value,
            'statusLabel' => $contact->status->label(),
        ] : [
            'id' => $contact->id,
            'reference' => $contact->reference,
            'type' => $contact->type,
            'typeLabel' => $contact->typeLabel(),
            'sender' => $this->sender($contact),
            'status' => $contact->status->value,
            'statusLabel' => $contact->status->label(),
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
            return $this->gone($request);
        }

        // SCRUM-587 (M3): one involving the viewer is for another administrator (the inbox shows it only as involved).
        if ($model->involvesAdmin($request->user())) {
            $request->session()->put('failureAlert', __('admin.involvement.support_message'));

            return Redirect::route('administrator.support_messages');
        }

        // Every opening, after the check above; never for the list. Not the page shown again straight after this
        // administrator marked it handled or reopened it -- that is the same look, already recorded.
        if (! $this->returningAfterStatusChange($request, $model)) {
            RecordAdminContentReadAction::new()->execute($request->user(), AdminContentAccess::CONTACT_MESSAGE, $model, owner: $model->senderUser());
        }

        $canReply = ReplyToContactAction::recipient($model) !== null;

        return Inertia::render('Admin/SupportMessage', [
            'message' => [
                'id' => $model->id,
                'reference' => $model->reference,
                'type' => $model->type,
                'typeLabel' => $model->typeLabel(),
                'status' => $model->status->value,
                'statusLabel' => $model->status->label(),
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
                    // SCRUM-582: a reply's words, and whether its email could not be sent.
                    ...($event->event === ContactEvent::REPLIED ? ['body' => $event->body, 'mailFailed' => $event->mail_failed_at !== null] : []),
                ])->all(),
                // SCRUM-582: false, with the reason, when there is no address left to reply to (an erased account).
                'canReply' => $canReply,
                'cannotReplyReason' => $canReply ? null : ReplyToContactAction::NO_ADDRESS,
                'replyMax' => ReplyToContactRequest::BODY_MAX,
                'replyAddressNote' => $this->replyAddressNote($model),
            ],
        ]);
    }

    public function transition(Request $request, int $contact)
    {
        if ($request->user()?->isNotAdmin() ?? true) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $model = Contact::find($contact);
        if (! $model) {
            return $this->gone($request);
        }

        // Back to the message's own page, which then records no second read (show()) -- a refused change too.
        $back = Redirect::route('administrator.support_messages.show', ['contact' => $model->id])->with(self::AFTER_STATUS_CHANGE, $model->id);

        $validator = validator($request->all(), ['status' => ['required', Rule::enum(ContactStatusEnum::class)]]);
        if ($validator->fails()) {
            return $back->withErrors($validator);
        }

        try {
            TransitionContactStatusAction::new()->execute($request->user(), $model, ContactStatusEnum::from($request->input('status')));

            return $back;
        } catch (Throwable $th) {
            return $back->withErrors(['alert' => $this->messageFor($th, $this->statusFor($th))]);
        }
    }

    // SCRUM-582 (SCRUM-560 M4): a reply, emailed to the sender (ReplyToContactAction). Back to the message's own page,
    // which records no second read -- like transition().
    public function reply(ReplyToContactRequest $request, int $contact)
    {
        if ($request->user()?->isNotAdmin() ?? true) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $model = Contact::find($contact);
        if (! $model) {
            return $this->gone($request);
        }

        $back = Redirect::route('administrator.support_messages.show', ['contact' => $model->id])->with(self::AFTER_STATUS_CHANGE, $model->id);

        try {
            ReplyToContactAction::new()->execute($request->user(), $model, $request->validated('body'));

            return $back;
        } catch (Throwable $th) {
            return $back->withErrors(['alert' => $this->messageFor($th, $this->statusFor($th))]);
        }
    }

    // SCRUM-582 (security review): when the reply goes to an address nobody has verified, the email leaves out the
    // sender's message (ContactReplyNotification::toVerifiedSender) -- the administrator is told why.
    private function replyAddressNote(Contact $contact): ?string
    {
        $recipient = ReplyToContactAction::recipient($contact);

        return match (true) {
            is_string($recipient) => __('mail.support_reply.unverified_guest'),
            $recipient instanceof User && ! ContactReplyNotification::toVerifiedSender($contact, $recipient) => __('mail.support_reply.unverified_account'),
            default => null,
        };
    }

    // The flash transition() leaves is only honoured when this administrator's opening of this message is already in the
    // read log -- so a status change posted without opening the page first can't show the words unrecorded.
    private function returningAfterStatusChange(Request $request, Contact $contact): bool
    {
        return $request->session()->get(self::AFTER_STATUS_CHANGE) === $contact->id
            && AdminContentAccess::query()
                ->where('admin_user_id', $request->user()->id)
                ->where('resource', AdminContentAccess::CONTACT_MESSAGE)
                ->where('subject_type', $contact->getMorphClass())
                ->where('subject_id', $contact->id)
                ->exists();
    }

    // SCRUM-587 (M3): of the messages $query would list, the ids $viewer sees only as "involved", found exactly
    // (Contact::involvesAdmin) from an SQL superset: sent by one of their people or counsellors (own, a ward's, or caring
    // for them), or about a therapy, group or session they might be involved in (AdminInvolvement).
    /** @return array<int, int> */
    private function involvedIds(Builder $query, User $viewer): array
    {
        $people = [...AdminInvolvement::people($viewer), ...AdminInvolvement::careCounsellorUserIds($viewer)];
        $counsellors = [...AdminInvolvement::counsellorIds($viewer), ...AdminInvolvement::careCounsellorIds($viewer)];
        $therapies = AdminInvolvement::therapyIds($viewer);
        $groups = AdminInvolvement::groupIds($viewer);

        return (clone $query)->reorder()->withoutEagerLoads()
            ->where(fn (Builder $query) => $query
                ->where(fn ($q) => $q->where('addedby_type', User::class)->whereIn('addedby_id', $people))
                ->orWhere(fn ($q) => $q->where('addedby_type', Counsellor::class)->whereIn('addedby_id', $counsellors ?: [0]))
                ->orWhere(fn ($q) => $q->where('about_type', Therapy::class)->whereIn('about_id', $therapies))
                ->orWhere(fn ($q) => $q->where('about_type', GroupTherapy::class)->whereIn('about_id', $groups))
                ->orWhere(fn ($q) => $q->where('about_type', Session::class)->whereIn('about_id', Session::withTrashed()->select('id')->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('for_type', Therapy::class)->whereIn('for_id', $therapies))
                    ->orWhere(fn ($q) => $q->where('for_type', GroupTherapy::class)->whereIn('for_id', $groups))))))
            ->get()
            ->filter(fn (Contact $contact) => $contact->involvesAdmin($viewer))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    private function gone(Request $request)
    {
        // Shown by the layout on the inbox (HandleInertiaRequestsV2 `failureAlert`).
        $request->session()->put('failureAlert', self::GONE);

        return Redirect::route('administrator.support_messages');
    }

    // The sender's name, email or organisation as a guest gave them; an account's names, username or email; or the
    // message's reference (SUP-000123, #123, 123).
    private function search(Builder $query, string $term): Builder
    {
        $id = Contact::idFromReference($term);

        return $query->where(fn (Builder $q) => $q
            ->whereContains(['name', 'email', 'organisation'], $term)
            // Closed accounts too (the account setup log's search does the same): the message is still theirs. An erased
            // one has no names or email left to match.
            ->orWhereHasMorph('addedby', [User::class], fn (Builder $people) => AdminSearch::person($people->withTrashed(), $term, withEmail: true))
            ->orWhereHasMorph('addedby', [Counsellor::class], fn (Builder $counsellors) => $counsellors->withTrashed()
                ->whereHas('user', fn (Builder $people) => AdminSearch::person($people->withTrashed(), $term, withEmail: true)))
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
