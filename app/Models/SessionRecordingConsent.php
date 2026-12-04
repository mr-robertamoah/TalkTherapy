<?php

namespace App\Models;

use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use InvalidArgumentException;

// SCRUM-489 (TT-3.4b): see the session_recording_consents migration. Never changed: a new answer is a new row, and a
// person's current answer is their latest one -- by id (insert order), never created_at, which a caller could set.
// Written only through record() (security review), so the person and the wording version can't be supplied loosely.
class SessionRecordingConsent extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $fillable = ['session_id', 'session_recording_id', 'user_id', 'decision', 'wording_version'];

    protected $casts = [
        'decision' => SessionRecordingConsentDecisionEnum::class,
        'created_at' => 'datetime',
    ];

    // The one way to write an answer: this person, this session, the current consent wording. A recording, if
    // given, must be this session's.
    public static function record(Session $session, User $user, SessionRecordingConsentDecisionEnum $decision, ?SessionRecording $recording = null): self
    {
        if ($recording && (int) $recording->session_id !== (int) $session->id) {
            throw new InvalidArgumentException('A recording consent can only name a recording of the same session.');
        }

        return static::create([
            'session_id' => $session->id,
            'session_recording_id' => $recording?->id,
            'user_id' => $user->id,
            'decision' => $decision,
            'wording_version' => config('video.recording.consent_wording_version'),
        ]);
    }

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

    // This person's current answer for the session: their latest row, or null if they never answered.
    public static function currentFor(int $sessionId, int $userId): ?self
    {
        return static::query()
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->first();
    }

    // Everyone's current answer for the session, keyed by user id.
    /** @return Collection<int, self> */
    public static function currentForSession(int $sessionId): Collection
    {
        return static::query()
            ->where('session_id', $sessionId)
            ->orderByDesc('id')
            ->get()
            ->unique('user_id')
            ->keyBy('user_id');
    }

    // A withdrawal by either person ends recording for the rest of the session (the user's decision): once this is
    // true, no new ask or agreement may be accepted for it (TT-3.4d).
    public static function sessionHasWithdrawal(int $sessionId): bool
    {
        return static::query()
            ->where('session_id', $sessionId)
            ->where('decision', SessionRecordingConsentDecisionEnum::withdraw)
            ->exists();
    }

    // SCRUM-491 (TT-3.4d): this person's current answer is an agreement naming THIS recording (an agreement to an
    // earlier recording in the session doesn't count -- consent is per recording).
    public static function hasAgreedTo(SessionRecording $recording, int $userId): bool
    {
        $answer = static::currentFor($recording->session_id, $userId);

        return $answer?->isAgreement() && (int) $answer->session_recording_id === (int) $recording->id;
    }

    public function isAgreement(): bool
    {
        return $this->decision === SessionRecordingConsentDecisionEnum::agree;
    }
}
