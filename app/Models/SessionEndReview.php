<?php

namespace App\Models;

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Enums\SessionEndReviewDecisionEnum;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionEndReviewStatusEnum;
use App\Support\AdminAuthority;
use App\Support\AdminInvolvement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// SCRUM-558: a session whose end an administrator has to decide (see the create_session_end_reviews migration). Created
// only by SendSessionEndToReviewAction, under the session's row lock.
class SessionEndReview extends Model
{
    protected $fillable = ['session_id', 'reason', 'note'];

    protected $casts = [
        'reason' => SessionEndReviewReasonEnum::class,
        'status' => SessionEndReviewStatusEnum::class,
        'decision' => SessionEndReviewDecisionEnum::class,
        'decided_at' => 'datetime',
        // A participant's words about their session, and an administrator's reasons: encrypted at rest, as a safety
        // flag's reason and notes are (SCRUM-32).
        'note' => 'encrypted',
        'decision_reason' => 'encrypted',
    ];

    // Never on the wire from a raw model: the admin pages build what they show (AdminSessionEndReviewController).
    protected $hidden = ['note', 'decision_reason', 'raised_by_type', 'raised_by_id', 'open_session_id'];

    protected $attributes = [
        'status' => 'open',
    ];

    protected static function booted(): void
    {
        static::creating(function (SessionEndReview $review) {
            $review->public_id ??= (string) Str::ulid();
            $review->open_session_id = $review->status === SessionEndReviewStatusEnum::open ? $review->session_id : null;
        });
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(Session::class)->withTrashed();
    }

    // Who raised it: a participant (a dispute), or null when the platform did.
    public function raisedBy(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'raised_by_type', 'raised_by_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id')->withTrashed();
    }

    public function isOpen(): bool
    {
        return $this->status === SessionEndReviewStatusEnum::open;
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', SessionEndReviewStatusEnum::open->value);
    }

    // SCRUM-558 (M5 review): the session stopped waiting for its end other than by a decision (a person confirmed it, an
    // administrator moved it on, it was deleted) -- its open review closes undecided (superseded), leaving the queue
    // and the badges; decided_at is when, so the notes' retention applies as to a decided one. Run inside the change
    // (ChangeSessionStatusAction, under the session's lock; Session's deleting event).
    public static function closeOpenFor(int $sessionId): int
    {
        $closed = self::query()->where('open_session_id', $sessionId)->open()->update([
            'status' => SessionEndReviewStatusEnum::superseded->value,
            'decided_at' => now(),
            'open_session_id' => null,
            'updated_at' => now(),
        ]);

        if ($closed > 0) {
            GetAdminToDoCountsAction::forgetAfterCommit(['session_id' => $sessionId]);
        }

        return $closed;
    }

    // SCRUM-558 (M5 review): THE rule for which reviews $viewer can't open or decide, as ids (of $among, every review by
    // default) -- the queue, its badge and counts, the review page and deciding all use it:
    //  - about a session they are involved in (AdminAuthority::over): AdminInvolvement's superset of their therapies and
    //    groups, then checked exactly (sessions and their therapies loaded together, not one by one);
    //  - about a session whose counsellor (a group's: any of them, its counsellor creator too) is one of theirs, or is
    //    caring for them or a ward (AdminAuthority::overCounsellor, the user's rule -- AdminInvolvement::
    //    partyCounsellorIds, exact in SQL);
    //  - whose session is gone for good (nothing to judge it by -- fails closed).
    /** @return array<int, int> */
    public static function hiddenFromIds(User $viewer, ?Builder $among = null): array
    {
        $therapies = AdminInvolvement::careSubjectIds($viewer, Therapy::class) ?: [0];
        $groups = AdminInvolvement::careSubjectIds($viewer, GroupTherapy::class) ?: [0];
        $counsellors = AdminInvolvement::partyCounsellorIds($viewer) ?: [0];

        $sessionsOf = fn ($therapyIds, $groupIds) => Session::withTrashed()->select('id')->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('for_type', Therapy::class)->whereIn('for_id', $therapyIds))
            ->orWhere(fn ($q) => $q->where('for_type', GroupTherapy::class)->whereIn('for_id', $groupIds)));

        $byCounsellor = ($among ? clone $among : self::query())
            ->where(fn (Builder $q) => $q
                ->whereNull('session_id')
                ->orWhereIn('session_id', $sessionsOf(
                    Therapy::withTrashed()->select('id')->whereIn('counsellor_id', $counsellors),
                    GroupTherapy::withTrashed()->select('id')->where(fn ($q) => $q
                        ->whereIn('id', DB::table('counsellor_group_therapy')->whereIn('counsellor_id', $counsellors)->select('group_therapy_id'))
                        ->orWhere(fn ($q) => $q->where('addedby_type', Counsellor::class)->whereIn('addedby_id', $counsellors))),
                )))
            ->pluck('id');

        $involved = ($among ? clone $among : self::query())
            ->whereIn('session_id', $sessionsOf($therapies, $groups))
            ->whereNotIn('id', $byCounsellor->all() ?: [0])
            ->with(['session' => fn ($q) => $q->select(['id', 'for_type', 'for_id', 'deleted_at'])->with('for')])
            ->get(['id', 'session_id'])
            ->reject(fn (self $review) => $review->session && AdminAuthority::over($viewer, $review->session))
            ->pluck('id');

        return $byCounsellor->merge($involved)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    // Whether $viewer may open and decide this review (hiddenFromIds, for one).
    public function isForAdmin(User $viewer): bool
    {
        return $viewer->isAdmin() && ! in_array((int) $this->id, self::hiddenFromIds($viewer, self::query()->whereKey($this->id)), true);
    }
}
