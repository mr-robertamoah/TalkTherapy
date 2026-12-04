<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Jobs\EndSessionRecordingsJob;
use App\Models\SessionRecording;
use App\Support\RecordingComplaintHold;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

// SCRUM-491 (TT-3.4d, review): every recording of one session is stopped -- and, with a deletion reason, deleted
// through the one delete path. Used when someone withdraws (consent_withdrawn), when the therapy is deleted
// (therapy_deleted, or admin_deleted when an administrator asked for the recordings to go now), and (stop only) when
// the session ends or is deleted.
//
// The user's decision (2026-12-04): therapy_deleted gives way to a complaint. While the session has an open complaint
// (RecordingComplaintHold, checked when it runs) its recordings are only stopped and kept -- marked
// kept_after_therapy_deletion_at, their expiry brought forward to at most video.recording.deleted_therapy_retention_days
// from now -- and deleted at that expiry once no complaint holds them (the reconciler, then TT-3.4f's sweep).
// consent_withdrawn and admin_deleted never wait for a complaint. Never asks SessionRecordingFeature::isOn():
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
        $stopFailed = false;

        if (in_array($recording->status, SessionRecordingStatusEnum::stoppable(), true)) {
            try {
                StopSessionRecordingAction::new()->execute($recording);
            } catch (Throwable $exception) {
                // A delete stops it again (best effort); a stop alone is retried by the queued run and the reconciler.
                Log::warning('A session recording could not be stopped at the provider; it is retried.', [
                    'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                ]);

                $stopFailed = true;

                if (! $deleteWith) {
                    return false;
                }
            }
        }

        if (! $deleteWith) {
            return true;
        }

        // Kept, not deleted (and the cap reached means it goes after all). Review L3: a stop that failed makes this
        // false, so the queued run retries the stop of a recording it is keeping.
        if ($deleteWith === SessionRecordingDeletionReasonEnum::therapy_deleted && RecordingComplaintHold::holds($recording)) {
            $this->keepForComplaint($recording);

            return ! $stopFailed;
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

    // A deleted therapy's recording under an open complaint: kept, its expiry no later than the deleted-therapy window
    // (or its normal retention, if that ends sooner). Once only -- the window runs from the deletion.
    private function keepForComplaint(SessionRecording $recording): void
    {
        $retention = $recording->expires_at ?? now()->addDays((int) config('video.recording.retention_days'));
        $window = now()->addDays((int) config('video.recording.deleted_therapy_retention_days'));

        $expiresAt = $retention->lt($window) ? $retention : $window;

        $kept = SessionRecording::query()
            ->whereKey($recording->id)
            ->whereNull('kept_after_therapy_deletion_at')
            ->update(['kept_after_therapy_deletion_at' => now(), 'expires_at' => $expiresAt]) === 1;

        $recording->refresh();

        // Review L4.
        if ($kept) {
            Log::info('A deleted therapy\'s session recording was kept because of an open complaint.', [
                'session_recording_id' => $recording->id, 'session_id' => $recording->session_id,
                'report_ids' => RecordingComplaintHold::openReportIdsFor($recording->session_id), 'expires_at' => $expiresAt->toIso8601String(),
            ]);
        }
    }
}
