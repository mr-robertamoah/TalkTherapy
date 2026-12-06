<?php

use App\Models\VideoSessionSpeakingGrant;

// SCRUM-497 (review): the one idle rule every caller shares -- the sweep, a revoke's re-check, the rejoin's carry, the
// join payload and the resume. A grant exactly at the cutoff is idle.

beforeEach(function () {
    config(['video.speaking_grant_idle_timeout' => 300]);
    $this->freezeSecond();
});

test('the idle clock starts at the last activity, or at the grant before the first ping', function () {
    $pinged = new VideoSessionSpeakingGrant(['granted_at' => now()->subHour(), 'last_activity_at' => now()->subSeconds(10)]);
    $neverPinged = new VideoSessionSpeakingGrant(['granted_at' => now()->subSeconds(20)]);

    expect($pinged->idleSince()->equalTo(now()->subSeconds(10)))->toBeTrue()
        ->and($neverPinged->idleSince()->equalTo(now()->subSeconds(20)))->toBeTrue()
        ->and(VideoSessionSpeakingGrant::idleCutoff()->equalTo(now()->subSeconds(300)))->toBeTrue();
});

test('a grant is idle from exactly the timeout, and the seconds left agree with that boundary', function (int $secondsAgo, bool $idle, int $left) {
    $grant = new VideoSessionSpeakingGrant(['granted_at' => now()->subHour(), 'last_activity_at' => now()->subSeconds($secondsAgo)]);

    expect($grant->isIdleAt(VideoSessionSpeakingGrant::idleCutoff()))->toBe($idle)
        ->and($grant->secondsUntilIdle())->toBe($left);
})->with([
    'fresh' => [0, false, 300],
    'one second short' => [299, false, 1],
    'exactly at the timeout' => [300, true, 0],
    'past it' => [400, true, 0],
]);
