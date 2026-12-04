<?php

namespace App\Jobs;

use App\Actions\Recording\StartSessionRecordingAction;
use App\Models\SessionRecording;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

// SCRUM-490 (TT-3.4c): StartSessionRecordingAction, queued -- it re-checks the toggle, the eligibility gate and both
// consents when it runs. One try: a start the provider may have received must never be sent twice (a lost answer is
// left to the reconciler).
class StartSessionRecordingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public function __construct(public int $sessionRecordingId) {}

    public function handle(): void
    {
        $recording = SessionRecording::query()->find($this->sessionRecordingId);

        if ($recording) {
            StartSessionRecordingAction::new()->execute($recording);
        }
    }
}
