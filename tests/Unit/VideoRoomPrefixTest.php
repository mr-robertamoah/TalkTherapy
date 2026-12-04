<?php

use App\Support\VideoRoomPrefix;

// SCRUM-490 (security re-check N3): config('video.room_prefix').

test('the default prefix is the app name, environment and APP_URL host', function () {
    expect(VideoRoomPrefix::from(null, 'TalkTherapy', 'production', 'https://talktherapy.com'))->toBe('talktherapy-production-talktherapy-com-')
        ->and(VideoRoomPrefix::from('', 'TalkTherapy', 'production', 'https://staging.talktherapy.com'))->toBe('talktherapy-production-staging-talkthe-');
});

test('two deployments sharing APP_NAME and APP_ENV get different prefixes from their hosts', function () {
    expect(VideoRoomPrefix::from(null, 'TalkTherapy', 'production', 'https://eu.example.org'))
        ->not->toBe(VideoRoomPrefix::from(null, 'TalkTherapy', 'production', 'https://us.example.org'));
});

test('blank parts fall back, and no URL leaves the host out', function () {
    expect(VideoRoomPrefix::from(null, '', '', ''))->toBe('app-production-')
        ->and(VideoRoomPrefix::from(null, '!!!', null, 'not a url'))->toBe('app-production-');
});

test('an explicit prefix is slugged and wins', function () {
    expect(VideoRoomPrefix::from('TT Prod EU', 'TalkTherapy', 'production', 'https://talktherapy.com'))->toBe('tt-prod-eu-');
});

test('the prefix is never longer than 40 characters, however long the parts or the override', function (?string $override) {
    $prefix = VideoRoomPrefix::from($override, str_repeat('Name', 20), str_repeat('environment', 5), 'https://'.str_repeat('host', 30).'.example.com');

    expect(strlen($prefix))->toBeLessThanOrEqual(VideoRoomPrefix::MAX_LENGTH)
        ->and($prefix)->toEndWith('-')
        ->and($prefix)->toMatch('/^[a-z0-9-]+-$/')
        ->and($prefix)->not->toContain('--');
})->with([null, str_repeat('very long prefix ', 10)]);

test('the configured prefix comes from the environment', function () {
    putenv('VIDEO_ROOM_PREFIX=Staging One');

    try {
        expect((require base_path('config/video.php'))['room_prefix'])->toBe('staging-one-');
    } finally {
        putenv('VIDEO_ROOM_PREFIX');
    }
});
