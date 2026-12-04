<?php

namespace App\Jobs;

use App\Actions\Recording\EndSessionRecordingsAction;
use App\Enums\SessionRecordingDeletionReasonEnum;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-491 (TT-3.4d, devops review R1): the provider half of a withdrawal -- stop and delete every recording of the
// session (consent_withdrawn). The withdrawal request itself only writes the withdrawal and marks the stops, so it
// never waits on the provider. On the urgent queue, queued after commit, retried with backoff; the reconciler deletes
// anything still left in a withdrawn session.
class DeleteWithdrawnSessionRecordingsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 4;

    public $backoff = [10, 30, 90];

    public function __construct(public int $sessionId)
    {
        $this->onQueue('urgent');
    }

    public function handle(): void
    {
        EndSessionRecordingsAction::new()->execute($this->sessionId, SessionRecordingDeletionReasonEnum::consent_withdrawn);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('A withdrawn session\'s recordings could not all be deleted from the queue; the reconciler will keep trying.', [
            'session_id' => $this->sessionId, 'error' => class_basename($exception),
        ]);
    }
}
