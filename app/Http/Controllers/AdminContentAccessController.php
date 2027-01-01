<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\AdminContentAccess;
use App\Models\Contact;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\HelpRequest;
use App\Models\License;
use App\Models\Message;
use App\Models\Request as ModelsRequest;
use App\Models\SafetyFlag;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyTopic;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

// SCRUM-360: the log of administrators reading content they could only reach as administrators.
// Super administrators only -- it shows who read what.
class AdminContentAccessController extends Controller
{
    // The kinds of thing a read can be about, by the short name the page filters with.
    private const SUBJECTS = [
        'therapy' => Therapy::class,
        'group' => GroupTherapy::class,
        'session' => Session::class,
        'message' => Message::class,
        'discussion' => Discussion::class,
        'topic' => TherapyTopic::class,
        'license' => License::class,
        'request' => ModelsRequest::class,
        'help' => HelpRequest::class,
        // SCRUM-580
        'support_message' => Contact::class,
        // SCRUM-32: safety flags deliberately not filterable by id (security review: an involved super
        // administrator mustn't be able to pick out the flag about someone close to them).
    ];

    // SCRUM-555: what each kind of read is called (the filter and each row; was in the page).
    private const RESOURCE_LABELS = [
        'therapy' => 'therapy page',
        'session' => 'session details',
        'session_messages' => 'session messages',
        'session_list' => 'list of sessions',
        'session_attendance' => 'session attendance',
        'topic_messages' => 'topic messages',
        'topic_list' => 'list of topics',
        'message' => 'a message',
        'message_replies' => 'message replies',
        'message_attachment' => 'message attachment',
        'discussion_messages' => 'discussion messages',
        'license_document' => 'licence document',
        'identity_document' => 'identity document',
        'help_request_identity' => 'who asked for urgent help',
        'safety_flag_identity' => 'who a safety flag is about',
        'safety_flag_reason' => "a safety flag's reason",
        'session_recording' => 'a session recording (complaint review)',
        'contact_message' => 'a support message',
        'session_end_review' => 'a concern about a session\'s end',
        'session_closed' => 'closed a session (abandoned)',
        'sponsored_members_decided' => "made a group's organisation-sponsored members choice",
    ];

    // SCRUM-555: 20 a page with the shared filter bar (AdminListFilters): the kind of read (`resource`), the day it
    // happened (from/to) and the search. `admin` and `subject`/`subject_id` stay the page's own (links from a row and
    // other pages), checked as before.
    public function index(Request $request)
    {
        if (! $request->user()?->isSuperAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $list = AdminListFilters::fromRequest($request, options: ['resource' => self::resourceLabels()], search: true);

        $filters = $request->validate([
            'admin' => ['nullable', 'integer'],
            // SCRUM-366: everything read about one therapy, session, message or document.
            'subject' => ['nullable', Rule::in(array_keys(self::SUBJECTS))],
            'subject_id' => ['nullable', 'integer', 'required_with:subject'],
        ]);

        $search = $list->search;

        $query = AdminContentAccess::query()
            // SCRUM-385: the subject (and a message's session or discussion) and the file, for their
            // names -- eager-loaded so the labels below cost no query per row.
            ->with([
                'admin',
                'file',
                'subject' => fn (MorphTo $morphTo) => $morphTo->morphWith([Message::class => ['for']]),
            ])
            ->when($list->option('resource'), fn ($q, $resource) => $q->where('resource', $resource))
            ->when($filters['admin'] ?? null, fn ($q, $admin) => $q->where('admin_user_id', $admin))
            // SCRUM-390: the administrator's names and username.
            ->when($search, fn ($q, $term) => $q->whereHas('admin', fn ($q) => AdminSearch::person($q, $term)))
            ->when($filters['subject'] ?? null, fn ($q, $subject) => $q->where('subject_type', self::SUBJECTS[$subject])->where('subject_id', $filters['subject_id']))
            // Newest first -- the (created_at, id) index serves this order and the day range (append-only: the same order
            // as by id).
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $accesses = $list->paginate($list->whereDateBetween($query, 'created_at'))
            ->through(fn (AdminContentAccess $access) => [
                'id' => $access->id,
                'admin' => ['id' => $access->admin_user_id, 'name' => $access->admin?->name ?? 'a deleted account'],
                'resource' => $access->resource,
                'resourceLabel' => self::RESOURCE_LABELS[$access->resource] ?? $access->resource,
                'subject' => $this->subjectLabel($access->subject_type, $access->subject),
                'subjectKey' => array_search($access->subject_type, self::SUBJECTS, true) ?: null,
                'subjectId' => $access->subject_type === SafetyFlag::class ? null : $access->subject_id,
                'fileId' => $access->file_id,
                'fileName' => $access->file?->name,
                'page' => $access->page,
                'ip' => $access->ip,
                'at' => $access->created_at,
            ]);

        return Inertia::render('Admin/ContentAccesses', [
            'accesses' => $list->toProp($accesses),
            // The page's own filters (above the list's).
            'filters' => [
                'admin' => $filters['admin'] ?? null,
                'subject' => $filters['subject'] ?? null,
                'subject_id' => $filters['subject_id'] ?? null,
                'subjectLabel' => isset($filters['subject']) ? $this->filteredSubjectLabel($filters['subject'], $filters['subject_id']) : null,
            ],
        ]);
    }

    /** @return array<string, string> every kind of read => its label */
    private static function resourceLabels(): array
    {
        return collect(AdminContentAccess::RESOURCES)->mapWithKeys(fn (string $resource) => [$resource => self::RESOURCE_LABELS[$resource] ?? $resource])->all();
    }

    private function filteredSubjectLabel(string $subject, int $subjectId): string
    {
        $type = self::SUBJECTS[$subject];
        $model = $type::query()->when($type === Message::class, fn ($q) => $q->with('for'))->find($subjectId);

        return $this->subjectLabel($type, $model);
    }

    // SCRUM-385: what was read, by name rather than "Therapy #16" -- only super administrators
    // see this page, and they may see these names. A subject that has since been deleted (or
    // soft-deleted) is no longer loaded, so it falls back to "a deleted <type>".
    private function subjectLabel(?string $type, ?Model $subject): string
    {
        if (! $subject) {
            return 'a deleted '.match ($type) {
                Therapy::class => 'therapy',
                GroupTherapy::class => 'group therapy',
                Session::class => 'session',
                Message::class => 'message',
                Discussion::class => 'discussion',
                TherapyTopic::class => 'topic',
                License::class => 'licence',
                ModelsRequest::class => 'request',
                HelpRequest::class => 'help request',
                SafetyFlag::class => 'safety flag',
                Contact::class => 'support message',
                default => 'item',
            };
        }

        return match (true) {
            $subject instanceof Therapy => "Therapy: {$subject->name}",
            $subject instanceof GroupTherapy => "Group therapy: {$subject->name}",
            $subject instanceof Session => "Session: {$subject->name}",
            $subject instanceof Message => $subject->for?->name ? "A message in {$subject->for->name}" : 'A message',
            $subject instanceof Discussion => "Discussion: {$subject->name}",
            $subject instanceof TherapyTopic => "Topic: {$subject->name}",
            $subject instanceof License => 'A licence',
            $subject instanceof ModelsRequest => 'A verification request',
            $subject instanceof HelpRequest => "Urgent help request #{$subject->id}",
            $subject instanceof SafetyFlag => 'A safety flag',
            $subject instanceof Contact => "Support message {$subject->reference}",
            default => 'A document',
        };
    }
}
