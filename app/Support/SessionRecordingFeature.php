<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

// SCRUM-489 (TT-3.4b, the user's requirement): the one answer to "is session recording on?". Every recording entry
// point asks this, never config('video.recording.enabled') directly (an architecture test holds that): the flag only
// takes effect once everything recording needs is in place, and anything missing turns it off (fails closed).
//
// Outside local/testing (production, staging -- any other environment) recording also needs real private object
// storage for the session_recordings disk (TT-3.4h) and its provider's recording secret.
//
// Only starting new recording work depends on this. Deleting, withdrawing, retention and erasure must never check it
// (see the SCRUM-489 decision-log entry).
class SessionRecordingFeature
{
    public const ENABLED = 'enabled';

    public const SUPPORTED_PROVIDER = 'supported_provider';

    public const FAKE_PROVIDER_OUTSIDE_LOCAL = 'fake_provider_outside_local';

    public const PRIVATE_OBJECT_STORAGE = 'private_object_storage';

    public const PROVIDER_SECRET = 'provider_secret';

    // The config key of each real provider's recording secret (Daily: its webhook HMAC secret). A supported provider
    // with no entry here counts as missing one outside local/testing, so a new provider can't skip it by omission.
    // The fake needs none: it is refused outside local/testing anyway.
    private const PROVIDER_SECRETS = [
        'daily' => 'video.recording.webhook_secret',
    ];

    private static bool $warned = false;

    public static function isOn(): bool
    {
        $missing = self::missingPrerequisites();

        if ($missing === []) {
            return true;
        }

        // Switched on but not ready: say what's missing, once per process (names only, never a value).
        if (! in_array(self::ENABLED, $missing, true) && ! self::$warned) {
            self::$warned = true;
            Log::warning('Session recording is switched on (RECORDING_ENABLED) but stays off until these are in place: '.implode(', ', $missing).'.');
        }

        return false;
    }

    /** @return list<string> what's missing (the constants above); empty when recording is on */
    public static function missingPrerequisites(): array
    {
        $missing = [];
        $provider = config('video.provider');
        $isLocal = app()->environment(['local', 'testing']);

        if (! config('video.recording.enabled')) {
            $missing[] = self::ENABLED;
        }

        if (! in_array($provider, (array) config('video.recording.supported_providers'), true)) {
            $missing[] = self::SUPPORTED_PROVIDER;
        }

        // The same guard as VideoServiceProvider's: the fake connects and records nobody.
        if ($provider === 'fake' && ! $isLocal) {
            $missing[] = self::FAKE_PROVIDER_OUTSIDE_LOCAL;
        }

        if (! $isLocal) {
            if (! self::diskIsPrivateObjectStorage((array) config('filesystems.disks.session_recordings'))) {
                $missing[] = self::PRIVATE_OBJECT_STORAGE;
            }

            $secretKey = self::PROVIDER_SECRETS[$provider] ?? null;

            if ($provider !== 'fake' && ! in_array(self::SUPPORTED_PROVIDER, $missing, true) && ($secretKey === null || blank(config($secretKey)))) {
                $missing[] = self::PROVIDER_SECRET;
            }
        }

        return $missing;
    }

    // Security review: S3 (or S3-compatible) only -- never local, sftp or a scoped wrapper -- and nothing that could
    // hand out a public link: no public visibility, no public url. SCRUM-490 review: and `throw` on, so a failed write
    // or delete raises instead of quietly returning false.
    private static function diskIsPrivateObjectStorage(array $disk): bool
    {
        return ($disk['driver'] ?? null) === 's3'
            && ($disk['visibility'] ?? 'private') !== 'public'
            && blank($disk['url'] ?? null)
            && ($disk['throw'] ?? false) === true;
    }

    // Tests only: lets the once-per-process warning be seen again.
    public static function forgetWarning(): void
    {
        self::$warned = false;
    }
}
