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
    ];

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
        return $this->morphTo('raised_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id')->withTrashed();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', SessionEndReviewStatusEnum::open->value);
    }
}
