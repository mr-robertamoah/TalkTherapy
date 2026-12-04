<?php

namespace App\Jobs;

use App\Actions\Recording\StopSessionRecordingAction;
use App\Models\SessionRecording;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-490 (TT-3.4c): StopSessionRecordingAction, queued and retried with backoff (a stop is safe to repeat). When
// every attempt fails the recording stays stopping and the reconciler keeps trying; the failed-job alert tells the
// admins.
class StopSessionRecordingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 4;

    public $backoff = [10, 30, 90];

    public function __construct(public int $sessionRecordingId) {}

    public function handle(): void
    {
        $recording = SessionRecording::query()->find($this->sessionRecordingId);

        if ($recording) {
            StopSessionRecordingAction::new()->execute($recording);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('A session recording could not be stopped at the provider; the reconciler will keep trying.', [
            'session_recording_id' => $this->sessionRecordingId,
            'error' => class_basename($exception),
        ]);
    }
}
