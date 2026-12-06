<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

// TT-3.2f-b/SCRUM-319: one grant-cycle per row, never deleted -- mirrors VideoConsent's own
// append-only shape exactly (see that model's own comment for the same reasoning). Anchored to a
// specific VideoSessionParticipant (a join-cycle row), not a bare (video_session_id, user_id)
// pair, so a rejoin never leaves an ambiguous "which cycle does this grant belong to" question.
class VideoSessionSpeakingGrant extends Model
{
    use HasFactory;

    protected $fillable = [
        'video_session_participant_id', 'granted_by_user_id', 'granted_at',
        'revoked_at', 'revoked_by_user_id', 'revocation_reason', 'last_activity_at',
        'carried_from_grant_id',
    ];

    protected $casts = [
        'granted_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_activity_at' => 'datetime',
    ];

    public function videoSessionParticipant()
    {
        return $this->belongsTo(VideoSessionParticipant::class);
    }

    public function grantedByUser()
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }

    public function revokedByUser()
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    // SCRUM-497: the grant an automatic rejoin carried this one forward from (null for a counsellor's own grant).
    public function carriedFrom()
    {
        return $this->belongsTo(self::class, 'carried_from_grant_id');
    }

    public function isActive(): bool
    {
        return is_null($this->revoked_at);
    }

    // SCRUM-497 (review): the one idle rule -- the idle sweep, a revoke's re-check, the rejoin's carry, the join payload
    // and the resume all ask these, so they agree on the boundary (a grant exactly at the cutoff is idle).
    //
    // When the idle clock started: the last activity ping, or the grant itself before the first one.
    public function idleSince(): Carbon
    {
        return $this->last_activity_at ?? $this->granted_at;
    }

    // Grants whose clock started at or before this are idle now.
    public static function idleCutoff(): Carbon
    {
        return now()->subSeconds((int) config('video.speaking_grant_idle_timeout'));
    }

    public function isIdleAt(Carbon $cutoff): bool
    {
        return $this->idleSince()->lessThanOrEqualTo($cutoff);
    }

    // Seconds left before the sweep may take it (0 once idle).
    public function secondsUntilIdle(): int
    {
        $cutoff = self::idleCutoff();

        return $this->isIdleAt($cutoff) ? 0 : (int) $cutoff->diffInSeconds($this->idleSince());
    }

    // TT-3.2f-f/h's own "is this participant currently granted?" lookup -- mirrors
    // VideoConsent::scopeWhereValidFor()'s identical shape.
    public function scopeWhereActiveFor($query, int $videoSessionParticipantId)
    {
        return $query
            ->where('video_session_participant_id', $videoSessionParticipantId)
            ->whereNull('revoked_at');
    }
}
