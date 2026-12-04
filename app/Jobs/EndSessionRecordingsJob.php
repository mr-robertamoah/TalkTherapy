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

// SCRUM-491 (TT-3.4d, review): EndSessionRecordingsAction from the queue -- the session ended or was deleted (stop),
// or its therapy was deleted (stop and delete, therapy_deleted). On the urgent queue: a recording that should stop
// must not wait behind a default-queue backlog. Retried with backoff; the reconciler is the backstop.
class EndSessionRecordingsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 4;

    public $backoff = [10, 30, 90];

    public function __construct(public int $sessionId, public ?string $deleteWith = null)
    {
        $this->onQueue('urgent');
    }

    public function handle(): void
    {
        EndSessionRecordingsAction::new()->execute($this->sessionId, $this->deleteWith ? SessionRecordingDeletionReasonEnum::from($this->deleteWith) : null);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('A session\'s recordings could not be stopped or deleted from the queue; the reconciler will keep trying.', [
            'session_id' => $this->sessionId, 'reason' => $this->deleteWith, 'error' => class_basename($exception),
        ]);
    }
}
