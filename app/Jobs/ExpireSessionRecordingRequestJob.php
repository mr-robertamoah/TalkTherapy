<?php

namespace App\Jobs;

use App\Actions\Recording\ExpireSessionRecordingRequestsAction;
use App\Models\SessionRecording;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

// SCRUM-491 (TT-3.4d): queued with a delay when the counsellor asks, to end the request as soon as its window
// closes (the reconciler's five-minute sweep is the backstop). Ends it only if it really has expired, so running
// early -- the sync queue ignores the delay -- does nothing.
class ExpireSessionRecordingRequestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;

    public $backoff = [10, 30];

    public function __construct(public int $sessionRecordingId) {}

    public function handle(): void
    {
        $recording = SessionRecording::query()->find($this->sessionRecordingId);

        if ($recording) {
            ExpireSessionRecordingRequestsAction::new()->expire($recording);
        }
    }
}
