<?php

namespace App\Http\Controllers;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\SessionEnd\DecideSessionEndAction;
use App\Enums\SessionEndReviewDecisionEnum;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionEndReviewStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\AdminContentAccess;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\SessionEndReview;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminListFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Throwable;

// SCRUM-558 (M5): "Sessions awaiting a decision" -- the session end reviews (session_end_reviews), 20 a page with the
// shared filter bar: status (open unless another, or "all", is asked for), reason, the day it was opened, and the search
// (a review's reference, pasted with its "SER-" or not). A review that isn't the viewer's to decide
// (SessionEndReview::hiddenFromIds: a session they are involved in, or whose counsellor is theirs or caring for them) is
// left out of the list before paging, and "not found" when opened. Opening one with a participant's words is recorded in
// the read log -- once: not again on the page shown after deciding it. Deciding it is DecideSessionEndAction.
class AdminSessionEndReviewController extends Controller
{
    public const GONE = 'That review no longer exists.';

    // Flashed by decide() for the page it goes back to (see show()).
    private const JUST_DECIDED = 'sessionEndReviewJustDecided';

    public function index(Request $request)
    {
        $viewer = $request->user();
        if (! $viewer?->isAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $list = AdminListFilters::fromRequest(
            $request,
            options: ['reason' => self::reasonOptions()],
            statuses: ['open' => 'waiting for a decision', 'decided' => 'decided', 'superseded' => 'closed undecided'],
            search: true,
            defaults: ['status' => SessionEndReviewStatusEnum::open->value],
        );

        $query = SessionEndReview::query()
            ->when($list->narrows('status'), fn (Builder $q) => $q->where('status', $list->status))
            ->when($list->option('reason'), fn (Builder $q, $reason) => $q->where('reason', $reason))
            // The reference shown on the page: the end of its public id (case-insensitive).
            ->when(self::searchTerm($list->search), fn (Builder $q, $term) => $q->where('public_id', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->whereNotIn('session_end_reviews.id', SessionEndReview::hiddenFromIds($viewer) ?: [0]);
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

        // A participant's words: recorded each time the page is opened -- not again on the page shown straight after
        // deciding it (or after a refused decision), which the administrator was already reading.
        $justDecided = $request->session()->get(self::JUST_DECIDED) === $model->public_id;
        if ($model->note !== null && ! $justDecided) {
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
                    'stillWaiting' => $session->status === SessionStatusEnum::held_confirmation->value,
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
        $request->session()->flash(self::JUST_DECIDED, $model->public_id);

        // Trimmed before its length is checked, as DecideSessionEndAction counts it.
        $request->merge(['reason' => is_string($request->input('reason')) ? trim($request->input('reason')) : $request->input('reason')]);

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

    // The review, when it is the viewer's to open and decide (SessionEndReview::isForAdmin); otherwise "not found", as a
    // missing one.
    private function find(string $publicId, User $viewer): ?SessionEndReview
    {
        $review = SessionEndReview::query()->where('public_id', $publicId)->with('session')->first();

        return $review && $review->isForAdmin($viewer) ? $review : null;
    }

    // Who raised a concern, as the therapy shows them to others (an anonymous client or member by their alias); a
    // guardian of its client or a member (a guardianship that counts, SCRUM-288) only as that -- their name could tell
    // who the client is; anyone else (a member who has since left, a guardianship that ended or no longer counts) as no
    // longer in it.
    private function raisedBy(SessionEndReview $review, Therapy|GroupTherapy|null $for): ?string
    {
        $by = $review->raisedBy;
        if (! $by instanceof User) {
            return $review->raised_by_id ? 'a closed account' : null;
        }

        if ($for && $for->isParticipant($by)) {
            return $for->displayNameOf($by);
        }

        $clientIds = $for ? collect([$for->addedby instanceof User ? $for->addedby->id : null])
            ->merge($for instanceof GroupTherapy ? $for->users()->pluck('users.id') : [])
            ->filter()->all() : [];

        if ($clientIds !== [] && Guardianship::query()->where('guardian_id', $by->id)->whereIn('ward_id', $clientIds)->active()->exists()) {
            return 'a guardian of someone in the session';
        }

        return 'someone no longer in the session';
    }

    // The search box takes a reference as the pages show it ("SER-" and the end of its public id) or without the prefix.
    private static function searchTerm(?string $search): ?string
    {
        $term = strtoupper(trim((string) $search));
        $term = str_starts_with($term, 'SER-') ? substr($term, 4) : $term;

        return $term === '' ? null : $term;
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
