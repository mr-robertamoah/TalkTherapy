<?php

namespace App\Jobs;

use App\Actions\Recording\CopyInSessionRecordingAction;
use App\Models\SessionRecording;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-493 (TT-3.4f): CopyInSessionRecordingAction from the queue -- queued (after commit) when a recording reaches
// processing, and by the reconciler for any still there. One per recording at a time (unique for 30 minutes): the
// reconciler may queue it again while one is waiting. While the provider is still finishing the file it is released and
// tried again a few times; after that, and after every try failing, the reconciler queues it again (and gives up after
// ReconcileSessionRecordingsAction::COPY_IN_REQUEUES_BEFORE_FAILED re-queues).
//
// Review R5: on its own `recordings` connection and queue (config/queue.php, retry_after 900) worked by its own
// supervisor program (docker/queue/supervisord.conf), so a long download has the time it needs without holding up the
// default queue or being handed to a second worker mid-way.
class CopyInSessionRecordingJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 5;

    public $backoff = [30, 60, 180, 600];

    public $uniqueFor = 1800;

    // Under the recordings connection's retry_after (900 s); the download itself gives up at
    // CopyInSessionRecordingAction::DOWNLOAD_TIMEOUT_SECONDS.
    public $timeout = 600;

    public const CONNECTION = 'recordings';

    public const QUEUE = 'recordings';

    public function __construct(public int $sessionRecordingId)
    {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return (string) $this->sessionRecordingId;
    }

    // After commit, so a job never runs before the processing status it acts on is visible.
    public static function dispatchFor(int $sessionRecordingId): void
    {
        static::dispatch($sessionRecordingId)->afterCommit();
    }

    public function handle(): void
    {
        $recording = SessionRecording::query()->find($this->sessionRecordingId);

        if (! $recording) {
            return;
        }

        if (CopyInSessionRecordingAction::new()->execute($recording) === CopyInSessionRecordingAction::NOT_READY && $this->attempts() < $this->tries) {
            $this->release(60 * $this->attempts());
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('A session recording could not be copied in from the queue; the reconciler will queue it again.', [
            'session_recording_id' => $this->sessionRecordingId, 'error' => class_basename($exception),
        ]);
    }
}
