<?php

namespace App\Models;

use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

// SCRUM-489 (TT-3.4b): see the session_recording_consents migration. Never changed: a new answer is a new row, and a
// person's current answer is their latest one.
class SessionRecordingConsent extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'decision' => SessionRecordingConsentDecisionEnum::class,
        'created_at' => 'datetime',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(Session::class)->withTrashed();
    }

    public function recording(): BelongsTo
    {
        return $this->belongsTo(SessionRecording::class, 'session_recording_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    // Rows newest first: by created_at, then id (two answers in the same second -- the later insert wins).
    public function scopeLatestFirst($query)
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    // This person's current answer for the session: their latest row, or null if they never answered.
    public static function currentFor(int $sessionId, int $userId): ?self
    {
        return static::query()
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->latestFirst()
            ->first();
    }

    // Everyone's current answer for the session, keyed by user id.
    /** @return Collection<int, self> */
    public static function currentForSession(int $sessionId): Collection
    {
        return static::query()
            ->where('session_id', $sessionId)
            ->latestFirst()
            ->get()
            ->unique('user_id')
            ->keyBy('user_id');
    }

    public function isAgreement(): bool
    {
        return $this->decision === SessionRecordingConsentDecisionEnum::agree;
    }
}
