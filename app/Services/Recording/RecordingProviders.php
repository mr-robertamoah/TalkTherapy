<?php

namespace App\Services\Recording;

use App\Contracts\RecordingProviderInterface;
use App\Models\SessionRecording;
use App\Services\Daily\DailyRecordingProvider;
use App\Services\Fake\FakeRecordingProvider;
use Illuminate\Contracts\Container\Container;
use LogicException;

// SCRUM-490 (TT-3.4c): which recording adapter serves a provider name. RecordingProviderInterface is bound to the
// configured `video.provider`'s (VideoServiceProvider); a recording that already exists is acted on through the
// provider it was made on (session_recordings.provider), so switching providers can never send a stop or a delete to
// the wrong one -- a Daily recording deleted through the fake would stay at Daily.
class RecordingProviders
{
    public function __construct(private Container $app) {}

    public function named(string $provider): RecordingProviderInterface
    {
        return match ($provider) {
            'daily' => $this->app->make(DailyRecordingProvider::class),
            'fake' => $this->fake(),
            default => new UnsupportedRecordingProvider($provider),
        };
    }

    public function forRecording(SessionRecording $recording): RecordingProviderInterface
    {
        return $this->named($recording->provider);
    }

    // Whether recording runs on this provider at all (config('video.recording.supported_providers')) -- the reconciler
    // skips the rest. Not SessionRecordingFeature::isOn(): cleaning up must work with recording switched off.
    public function supports(string $provider): bool
    {
        return in_array($provider, (array) config('video.recording.supported_providers'), true)
            && ($provider !== 'fake' || $this->fakeIsAllowed());
    }

    // The same guard as the fake video provider's (VideoServiceProvider, SCRUM-458): local development and tests only.
    private function fake(): FakeRecordingProvider
    {
        if (! $this->fakeIsAllowed()) {
            throw new LogicException('The fake recording provider is for local development and tests only, never '.$this->app->environment().'.');
        }

        return $this->app->make(FakeRecordingProvider::class);
    }

    private function fakeIsAllowed(): bool
    {
        return $this->app->environment(['local', 'testing']);
    }
}
