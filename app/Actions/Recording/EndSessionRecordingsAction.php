<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Jobs\EndSessionRecordingsJob;
use App\Models\SessionRecording;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

// SCRUM-491 (TT-3.4d, review): every recording of one session is stopped -- and, with a deletion reason, deleted
// through the one delete path. Used when someone withdraws (consent_withdrawn), when the therapy is deleted
// (therapy_deleted), and (stop only) when the session ends or is deleted. Never asks SessionRecordingFeature::isOn():
// stopping and deleting are the safe direction. Runs from the queue (EndSessionRecordingsJob,
// DeleteWithdrawnSessionRecordingsJob) and the reconciler, never inside a database transaction, since it calls the
// provider; the reconciler is its backstop.
class EndSessionRecordingsAction extends Action
{
    // Queues it once the surrounding transaction (if any) commits -- only when the session has something to stop
    // (or, with a reason, to delete), so ending an ordinary session queues nothing.
    public static function queue(int $sessionId, ?SessionRecordingDeletionReasonEnum $deleteWith = null): void
    {
        $pending = SessionRecording::query()
            ->where('session_id', $sessionId)
            ->when(
                $deleteWith,
                fn ($query) => $query->where('status', '!=', SessionRecordingStatusEnum::deleted->value),
                fn ($query) => $query->whereIn('status', SessionRecordingStatusEnum::valuesOf(SessionRecordingStatusEnum::stoppable())),
            )
            ->exists();

        if ($pending) {
            EndSessionRecordingsJob::dispatch($sessionId, $deleteWith?->value)->afterCommit();
        }
    }

    // How many recordings were deleted (always 0 without a reason). Throws if one couldn't be deleted -- after trying
    // them all -- so a queued run retries.
    public function execute(int $sessionId, ?SessionRecordingDeletionReasonEnum $deleteWith = null): int
    {
        $deleted = 0;
        $failed = false;

        SessionRecording::query()
            ->where('session_id', $sessionId)
            ->where('status', '!=', SessionRecordingStatusEnum::deleted->value)
            ->lazyById()
            ->each(function (SessionRecording $recording) use ($deleteWith, &$deleted, &$failed) {
                if (! $this->endOne($recording, $deleteWith)) {
                    $failed = true;
                } elseif ($deleteWith) {
                    $deleted++;
                }
            });

        if ($failed) {
            throw new RuntimeException("Session {$sessionId}'s recordings could not all be deleted yet.");
        }

        return $deleted;
    }

    // Stops one recording and, with a reason, deletes it. False when the delete failed (logged).
    public function endOne(SessionRecording $recording, ?SessionRecordingDeletionReasonEnum $deleteWith = null): bool
    {
        if (in_array($recording->status, SessionRecordingStatusEnum::stoppable(), true)) {
            try {
                StopSessionRecordingAction::new()->execute($recording);
            } catch (Throwable $exception) {
                // A delete stops it again (best effort); a stop alone is retried by the queued run and the reconciler.
                Log::warning('A session recording could not be stopped at the provider; it is retried.', [
                    'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                ]);

                if (! $deleteWith) {
                    return false;
                }
            }
        }

        if (! $deleteWith) {
            return true;
        }

        try {
            DeleteSessionRecordingAction::new()->execute($recording, $deleteWith);

            return true;
        } catch (Throwable $exception) {
            Log::error('A session recording that must be deleted could not be deleted yet; it is retried.', [
                'session_recording_id' => $recording->id, 'reason' => $deleteWith->value, 'error' => class_basename($exception),
            ]);

            return false;
        }
    }
}
