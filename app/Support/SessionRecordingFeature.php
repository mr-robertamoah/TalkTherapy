<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

// SCRUM-489 (TT-3.4b, the user's requirement): the one answer to "is session recording on?". Every recording entry
// point asks this, never config('video.recording.enabled') directly: the flag only takes effect once everything
// recording needs is in place, and anything missing turns it off (fails closed).
//
// Outside local/testing (production, and staging alike) recording also needs real private object storage for the
// session_recordings disk (not the local driver -- TT-3.4h) and, for Daily, the recording webhook secret.
class SessionRecordingFeature
{
    public const ENABLED = 'enabled';

    public const SUPPORTED_PROVIDER = 'supported_provider';

    public const FAKE_PROVIDER_OUTSIDE_LOCAL = 'fake_provider_outside_local';

    public const PRIVATE_OBJECT_STORAGE = 'private_object_storage';

    public const WEBHOOK_SECRET = 'webhook_secret';

    private static bool $warned = false;

    public static function isOn(): bool
    {
        $missing = static::missingPrerequisites();

        if ($missing === []) {
            return true;
        }

        // Switched on but not ready: say what's missing, once per process (names only, never a value).
        if (! in_array(self::ENABLED, $missing, true) && ! static::$warned) {
            static::$warned = true;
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
            if (in_array(config('filesystems.disks.session_recordings.driver'), [null, 'local'], true)) {
                $missing[] = self::PRIVATE_OBJECT_STORAGE;
            }

            if ($provider === 'daily' && blank(config('video.recording.webhook_secret'))) {
                $missing[] = self::WEBHOOK_SECRET;
            }
        }

        return $missing;
    }

    // Tests only: lets the once-per-process warning be seen again.
    public static function forgetWarning(): void
    {
        static::$warned = false;
    }
}
