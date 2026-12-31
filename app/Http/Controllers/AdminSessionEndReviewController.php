<?php

namespace App\Http\Controllers;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\SessionEnd\DecideSessionEndAction;
use App\Enums\SessionEndReviewDecisionEnum;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionEndReviewStatusEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\AdminContentAccess;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminAuthority;
use App\Support\AdminInvolvement;
use App\Support\AdminListFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Throwable;

// SCRUM-558 (M5): "Sessions awaiting a decision" -- the session end reviews (session_end_reviews), 20 a page with the
// shared filter bar: status (open unless another, or "all", is asked for), reason, the day it was opened, and the search
// (a review's reference). A review of a session the viewer is involved in (AdminAuthority::over) isn't theirs: left out
// of the list before paging (from AdminInvolvement's superset, checked exactly), and "not found" when opened. Opening one
// with a participant's words is recorded in the read log. Deciding it is DecideSessionEndAction.
class AdminSessionEndReviewController extends Controller
{
    public const GONE = 'That review no longer exists.';

    public function index(Request $request)
    {
        $viewer = $request->user();
        if (! $viewer?->isAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $list = AdminListFilters::fromRequest(
            $request,
            options: ['reason' => self::reasonOptions()],
            statuses: ['open' => 'waiting for a decision', 'decided' => 'decided'],
            search: true,
            defaults: ['status' => SessionEndReviewStatusEnum::open->value],
        );

        $query = SessionEndReview::query()
            ->when($list->narrows('status'), fn (Builder $q) => $q->where('status', $list->status))
            ->when($list->option('reason'), fn (Builder $q, $reason) => $q->where('reason', $reason))
            // The reference shown on the page: the end of its public id (case-insensitive).
            ->when($list->search, fn (Builder $q, $term) => $q->where('public_id', 'like', '%'.strtoupper(addcslashes($term, '%_\\')).'%'))
            ->whereNotIn('session_end_reviews.id', $this->involvedIds($viewer));
        $list->whereDateBetween($query, 'session_end_reviews.created_at');

        $reviews = $list->paginate($query->with('session:id,for_type,for_id')->latest('id'))->through(fn (SessionEndReview $review) => [
            'id' => $review->public_id,
            'reference' => self::reference($review),
            'reason' => $review->reason->value,
            'reasonLabel' => self::reasonLabel($review->reason),
            'status' => $review->status->value,
            'kind' => $review->session?->for_type === GroupTherapy::class ? 'group' : 'individual',
            'decision' => $review->decision?->value,
            'createdAt' => $review->created_at,
            'decidedAt' => $review->decided_at,
        ]);

        return Inertia::render('Admin/SessionEndReviews', [
            'reviews' => $list->toProp($reviews),
        ]);
    }

    public function show(Request $request, string $review)
    {
        $viewer = $request->user();
        if (! $viewer?->isAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $model = $this->find($review, $viewer);
        if (! $model) {
            return $this->gone($request);
        }

        $session = $model->session;
        $for = in_array($session->for_type, [Therapy::class, GroupTherapy::class], true) ? $session->for_type::withTrashed()->find($session->for_id) : null;

        // A participant's words: recorded each time the page is opened.
        if ($model->note !== null) {
            RecordAdminContentReadAction::new()->execute($viewer, AdminContentAccess::SESSION_END_REVIEW, $model, $for instanceof Therapy || $for instanceof GroupTherapy ? $for : null, owner: $model->raisedBy instanceof User ? $model->raisedBy : null);
        }

        return Inertia::render('Admin/SessionEndReview', [
            'review' => [
                'id' => $model->public_id,
                'reference' => self::reference($model),
                'reason' => $model->reason->value,
                'reasonLabel' => self::reasonLabel($model->reason),
                'status' => $model->status->value,
                'note' => $model->note,
                'raisedBy' => $this->raisedBy($model, $for),
                'createdAt' => $model->created_at,
                'decision' => $model->decision?->value,
                'decisionReason' => $model->decision_reason,
                'decidedAt' => $model->decided_at,
                'decidedBy' => $model->decided_by_id ? ($model->decidedBy?->name ?? 'a deleted account') : null,
                'session' => [
                    'name' => $session->name,
                    'status' => $session->status,
                    'type' => $session->type,
                    'startTime' => $session->start_time,
                    'endTime' => $session->end_time,
                    'endRequestedAt' => $session->end_requested_at,
                    'endRemindedAt' => $session->end_reminded_at,
                    'endAutoConfirmedAt' => $session->end_auto_confirmed_at,
                    'stillWaiting' => $session->status === 'HELD_CONFIRMATION',
                ],
                'therapy' => $for ? [
                    'kind' => $for instanceof GroupTherapy ? 'group' : 'individual',
                    'name' => $for->name,
                    'client' => $for instanceof Therapy && $for->addedby instanceof User ? $for->displayNameOf($for->addedby) : null,
                    'counsellor' => $for instanceof Therapy ? $for->counsellor?->getName() : null,
                    'members' => $for instanceof GroupTherapy ? $for->users()->count() : null,
                    // The administrator may still decide it held; the page says so first.
                    'cannotProceed' => ! $for->canProceed(),
                ] : null,
                'decisionReasonMin' => DecideSessionEndAction::REASON_MIN,
                'decisionReasonMax' => DecideSessionEndAction::REASON_MAX,
            ],
        ]);
    }

    public function decide(Request $request, string $review)
    {
        $viewer = $request->user();
        if (! $viewer?->isAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $model = $this->find($review, $viewer);
        if (! $model) {
            return $this->gone($request);
        }

        $back = Redirect::route('administrator.session_end_reviews.show', ['review' => $model->public_id]);

        $validated = validator($request->all(), [
            'decision' => ['required', Rule::enum(SessionEndReviewDecisionEnum::class)],
            'reason' => ['required', 'string', 'min:'.DecideSessionEndAction::REASON_MIN, 'max:'.DecideSessionEndAction::REASON_MAX],
        ]);
        if ($validated->fails()) {
            return $back->withErrors($validated);
        }

        try {
            DecideSessionEndAction::new()->execute($viewer, $model, SessionEndReviewDecisionEnum::from($request->input('decision')), $request->input('reason'));

            return $back;
        } catch (Throwable $th) {
            return $back->withErrors(['alert' => $this->messageFor($th, $this->statusFor($th))]);
        }
    }

    // The review, when the viewer oversees its session (one they are involved in is "not found", as a missing one).
    private function find(string $publicId, User $viewer): ?SessionEndReview
    {
        $review = SessionEndReview::query()->where('public_id', $publicId)->first();
        if (! $review) {
            return null;
        }

        $session = Session::withTrashed()->find($review->session_id);

        return $session && AdminAuthority::over($viewer, $session) ? $review->setRelation('session', $session) : null;
    }

    // Of every review, the ids of those about a session $viewer is involved in: from AdminInvolvement's superset of the
    // therapies and groups they might be involved in, checked exactly (AdminAuthority::over); and any whose session is
    // gone (nothing to decide, and nothing to judge it by -- fails closed).
    /** @return array<int, int> */
    private function involvedIds(User $viewer): array
    {
        $therapies = AdminInvolvement::careSubjectIds($viewer, Therapy::class);
        $groups = AdminInvolvement::careSubjectIds($viewer, GroupTherapy::class);

        return SessionEndReview::query()
            ->where(fn (Builder $q) => $q
                ->whereNull('session_id')
                ->orWhereIn('session_id', Session::withTrashed()->select('id')->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('for_type', Therapy::class)->whereIn('for_id', $therapies ?: [0]))
                    ->orWhere(fn ($q) => $q->where('for_type', GroupTherapy::class)->whereIn('for_id', $groups ?: [0])))))
            ->get(['id', 'session_id'])
            ->filter(function (SessionEndReview $review) use ($viewer) {
                $session = $review->session_id ? Session::withTrashed()->find($review->session_id) : null;

                return ! $session || ! AdminAuthority::over($viewer, $session);
            })
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    // Who raised a concern, as the therapy shows them to others (an anonymous client or member by their alias); a
    // guardian (not in it) only as that -- their name could tell who the client is.
    private function raisedBy(SessionEndReview $review, Therapy|GroupTherapy|null $for): ?string
    {
        $by = $review->raisedBy;
        if (! $by instanceof User) {
            return $review->raised_by_id ? 'a closed account' : null;
        }

        if ($for && $for->isParticipant($by)) {
            return $for->displayNameOf($by);
        }

        return 'a guardian of someone in the session';
    }

    public static function reasonLabel(SessionEndReviewReasonEnum $reason): string
    {
        return match ($reason) {
            SessionEndReviewReasonEnum::disputed => 'A concern was raised',
            SessionEndReviewReasonEnum::cannotProceed => 'Its therapy can\'t go on',
            SessionEndReviewReasonEnum::partyGone => 'Someone needed has left',
            SessionEndReviewReasonEnum::backlog => 'Waiting since before automatic confirmation',
        };
    }

    /** @return array<string, string> */
    private static function reasonOptions(): array
    {
        return collect(SessionEndReviewReasonEnum::cases())->mapWithKeys(fn ($reason) => [$reason->value => self::reasonLabel($reason)])->all();
    }

    // What the pages call a review: its public id's last 8 characters.
    private static function reference(SessionEndReview $review): string
    {
        return 'SER-'.substr($review->public_id, -8);
    }

    private function gone(Request $request)
    {
        $request->session()->put('failureAlert', self::GONE);

        return Redirect::route('administrator.session_end_reviews');
    }
}
