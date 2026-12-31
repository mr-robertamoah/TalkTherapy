<?php

namespace App\Models;

use App\Enums\SessionEndReviewDecisionEnum;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionEndReviewStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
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
}
