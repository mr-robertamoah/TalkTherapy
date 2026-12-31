<?php

namespace App\Support;

use App\Models\Counsellor;
use App\Models\User;
use Carbon\CarbonInterface;

// SCRUM-31: how long a counsellor's platform verification lasts, when they're reminded, and when
// they may re-verify early (config/counsellor.php). Defined once here; everything else reads it.
final class CounsellorVerification
{
    // SCRUM-576: how long an administrator's reason for a verification decision may be -- revoking one
    // (EnsureCanRevokeCounsellorVerificationAction) and verifying one directly (VerifyCounsellorDirectlyAction, the
    // account-setup forms). Counted after trimming.
    public const REASON_MIN = 10;

    public const REASON_MAX = 1000;

    // The same as validation rules (the input is trimmed by the TrimStrings middleware).
    public static function reasonRules(): array
    {
        return ['required', 'string', 'min:'.self::REASON_MIN, 'max:'.self::REASON_MAX];
    }

    // Whether $reason (trimmed) is long enough and not too long.
    public static function reasonFits(string $reason): bool
    {
        $length = mb_strlen(trim($reason));

        return $length >= self::REASON_MIN && $length <= self::REASON_MAX;
    }

    public static function periodMonths(): int
    {
        return max(1, (int) config('counsellor.verification_validity_months', 12));
    }

    /** @return array<int, int> days before the end, largest first */
    // The one place the setting is parsed (SCRUM-389): "30,7" or an array; positive whole days only,
    // without repeats, largest first. Falls back to 30 and 7.
    public static function reminderDays(): array
    {
        $raw = config('counsellor.verification_reminder_days', '30,7');
        $days = array_map('intval', is_array($raw) ? $raw : explode(',', (string) $raw));
        $days = array_values(array_unique(array_filter($days, fn (int $day) => $day > 0)));
        rsort($days);

        return $days ?: [30, 7];
    }

    // How long before the end a counsellor may re-verify (and admins count them as due).
    public static function renewalWindowDays(): int
    {
        return self::reminderDays()[0];
    }

    // Whether $counsellor may ask to be verified (again) now: never verified, ended, revoked, or
    // within the renewal window.
    public static function mayRequest(Counsellor $counsellor): bool
    {
        return $counsellor->isNotVerified()
            || $counsellor->verification_expires_at->lte(now()->addDays(self::renewalWindowDays()));
    }

    public static function isRenewalOpen(Counsellor $counsellor): bool
    {
        return $counsellor->isVerified() && self::mayRequest($counsellor);
    }

    // The end date an accepted verification sets now: the full period from the current end while it
    // is still current (renewing early loses nothing), otherwise from now.
    public static function nextExpiry(Counsellor $counsellor): CarbonInterface
    {
        $from = $counsellor->isVerified() ? $counsellor->verification_expires_at : now();

        return $from->copy()->addMonths(self::periodMonths());
    }

    // SCRUM-30: what a counsellor's resources say about their verification. Anyone (signed out too):
    // only the public state (a revocation reads as ended). The counsellor themselves and
    // administrators: the true state, since when, until when, and whether renewal is open. The
    // counsellor alone: whether a request of theirs is waiting (the one query, run only for them).
    public static function projection(Counsellor $counsellor, ?User $viewer = null): array
    {
        $state = $counsellor->verificationState();
        $isOwner = $viewer && (int) $counsellor->user_id === $viewer->id;

        // SCRUM-587 (M3): an administrator's view only for a counsellor not caring for them or a ward -- their own
        // counsellor's verification reads to them as it does to any client.
        if (! $isOwner && (! $viewer?->isAdmin() || AdminAuthority::involvedWithCounsellor($viewer, $counsellor))) {
            return ['state' => $state->publicValue()];
        }

        return [
            'state' => $state->value,
            'verifiedSince' => $counsellor->verified_at?->toJSON(),
            'expiresAt' => $counsellor->verified_at ? $counsellor->verification_expires_at?->toJSON() : null,
            'revokedAt' => $counsellor->verification_revoked_at?->toJSON(),
            'renewalOpen' => self::isRenewalOpen($counsellor),
            'mayRequest' => self::mayRequest($counsellor),
            ...($isOwner ? ['hasPendingRequest' => $counsellor->hasPendingCounsellorVerificationRequest()] : []),
        ];
    }
}
