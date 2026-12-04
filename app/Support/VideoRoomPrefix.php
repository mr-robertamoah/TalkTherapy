<?php

namespace App\Support;

use Illuminate\Support\Str;

// SCRUM-490 (review, security re-check N3): config('video.room_prefix') -- what every Daily room this deployment
// creates starts with, so the recording reconciler can tell this environment's rooms from another's on the same Daily
// domain. VIDEO_ROOM_PREFIX if set (recommended in production); else the app's name, environment and APP_URL host, so
// two deployments sharing APP_NAME and APP_ENV still differ by host. Always lowercase letters, digits and dashes,
// ending in "-", and at most MAX_LENGTH characters (a longer override is cut, never refused), so room creation never
// breaks on it (Daily allows up to 128 characters; ours add "session-{id}-{id}").
final class VideoRoomPrefix
{
    public const MAX_LENGTH = 40;

    public static function from(?string $override, ?string $appName, ?string $environment, ?string $appUrl): string
    {
        $prefix = Str::slug((string) $override);

        if ($prefix === '') {
            $prefix = implode('-', array_filter([
                self::part($appName, 12) ?: 'app',
                self::part($environment, 10) ?: 'production',
                // Dots become dashes, so "talktherapy.com" stays readable as "talktherapy-com".
                self::part(str_replace('.', '-', (string) parse_url((string) $appUrl, PHP_URL_HOST)), 15),
            ]));
        }

        return rtrim(Str::limit($prefix, self::MAX_LENGTH - 1, ''), '-').'-';
    }

    private static function part(?string $value, int $length): string
    {
        return trim(Str::limit(Str::slug((string) $value), $length, ''), '-');
    }
}
