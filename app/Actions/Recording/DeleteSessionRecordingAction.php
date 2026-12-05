<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Contracts\RecordingProviderInterface;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Services\Recording\RecordingProviders;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

// SCRUM-490 (TT-3.4c): the one delete path for a recording -- withdrawal, a participant's delete, the retention sweep,
// account erasure (TT-3.4d/f) and a stop that came while starting all go through here. Never asks
// SessionRecordingFeature::isOn(): deleting must work with recording switched off.
//
// In order: a recording still running at the provider is told to stop (best effort, a failure logged); our copy goes
// from the disk (a failure there throws, and the row is left as it was); the row becomes the deleted tombstone (the
// first reason wins); then the provider's copy is deleted and provider_deleted_at recorded. Our file and the tombstone
// never depend on the provider (security review): if its adapter can't even be resolved, or it can't delete yet
// (still finishing, or Daily's id not learned), that is logged, not thrown -- the row is already deleted for everyone,
// and the reconciler deletes the provider's copy later. Safe to run again: it only redoes what isn't done.
//
// SCRUM-493 (review R1): "our copy" is the row's path AND every file the copy-in may have stored for the recording
// (each attempt stores under `{session_id}/{recording_id}-<random>`), so a copy that lost a race or crashed mid-way never
// outlives the recording. The sweep re-runs this for a deleted row that still has a path (a disk failure, R2) and for
// recently deleted rows (a copy-in still writing when the row was deleted).
class DeleteSessionRecordingAction extends Action
{
    private ?RecordingProviderInterface $provider = null;

    // Security re-review N4: $deleteProviderCopy false leaves the provider's copy to the reconciler's budgeted step 2 (the
    // sweep's re-run over rows already deleted).
    public function execute(SessionRecording $recording, SessionRecordingDeletionReasonEnum $reason, bool $deleteProviderCopy = true): SessionRecording
    {
        $recording->refresh();

        if (in_array($recording->status, [SessionRecordingStatusEnum::starting, SessionRecordingStatusEnum::recording, SessionRecordingStatusEnum::stopping], true)) {
            try {
                $this->provider($recording)->stop($recording);
            } catch (Throwable $exception) {
                Log::warning('A session recording being deleted could not be stopped at the provider; the reconciler will stop it.', [
                    'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                ]);
            }
        }

        $this->deleteFiles($recording);

        $recording->transition(
            array_values(array_filter(SessionRecordingStatusEnum::cases(), fn ($status) => $status !== SessionRecordingStatusEnum::deleted)),
            SessionRecordingStatusEnum::deleted,
            [
                'deleted_at' => now(),
                'deletion_reason' => $reason->value,
                'stop_requested_at' => $recording->stop_requested_at ?? now(),
            ],
        );

        // Our copy is gone whichever call deleted the row. SCRUM-493: a copy-in that made it available between the refresh
        // above and the tombstone left a file this call hadn't seen -- deleted here (the transition refreshed the row).
        if ($recording->path) {
            $this->deleteFiles($recording);
            $recording->forceFill(['path' => null])->save();
        }

        if ($deleteProviderCopy) {
            self::deleteProviderCopy($recording, fn () => $this->provider($recording));
        }

        return $recording;
    }

    // Why a recording stopped while it was starting is deleted: a withdrawal if anyone in the session has withdrawn.
    public static function reasonForStopWhileStarting(int $sessionId): SessionRecordingDeletionReasonEnum
    {
        return SessionRecordingConsent::sessionHasWithdrawal($sessionId)
            ? SessionRecordingDeletionReasonEnum::consent_withdrawn
            : SessionRecordingDeletionReasonEnum::stopped_while_starting;
    }

    // SCRUM-493 (review R7): the one way a provider's copy is deleted once our side is settled -- this delete path and the
    // copy-in. True once it is gone (provider_deleted_at recorded). A failure is logged, never thrown: the reconciler's
    // step 2 retries it. $provider (a closure, so it is only resolved when needed) defaults to the recording's own.
    public static function deleteProviderCopy(SessionRecording $recording, ?Closure $provider = null): bool
    {
        if ($recording->provider_deleted_at) {
            return true;
        }

        if (! $recording->provider_recording_id && ! $recording->provider_instance_id) {
            return false;
        }

        try {
            ($provider ? $provider() : app(RecordingProviders::class)->forRecording($recording))->deleteProviderCopy($recording);
        } catch (Throwable $exception) {
            Log::warning('A session recording\'s provider copy could not be deleted yet; the reconciler will retry.', [
                'session_recording_id' => $recording->id,
                'error' => class_basename($exception),
            ]);

            return false;
        }

        $recording->forceFill(['provider_deleted_at' => now()])->save();

        return true;
    }

    // Security re-review N1: our files for a recording that is not being deleted -- one that became failed (a copy-in
    // given up, a provider failure while processing). Throws if the disk refuses a delete; the sweep retries.
    public function purgeFiles(SessionRecording $recording): void
    {
        $this->deleteFiles($recording);

        if ($recording->path) {
            $recording->forceFill(['path' => null])->save();
        }
    }

    // The row's file, and every copy-in file stored under the recording's prefix on our disk.
    private function deleteFiles(SessionRecording $recording): void
    {
        $prefix = "{$recording->session_id}/{$recording->id}-";
        $ours = Storage::disk(CopyInSessionRecordingAction::DISK);
        $paths = collect($ours->files((string) $recording->session_id))->filter(fn (string $path) => str_starts_with($path, $prefix));

        foreach ($paths as $path) {
            $this->deleteFile($ours, $path, $recording);
        }

        if ($recording->disk && $recording->path && ! ($recording->disk === CopyInSessionRecordingAction::DISK && $paths->contains($recording->path))) {
            $this->deleteFile(Storage::disk($recording->disk), $recording->path, $recording);
        }
    }

    // A delete the disk reports as failed throws, leaving the row as it was.
    private function deleteFile(mixed $disk, string $path, SessionRecording $recording): void
    {
        if (! $disk->delete($path)) {
            throw new RuntimeException("Session recording {$recording->id}'s file could not be deleted.");
        }
    }

    // Resolved only when needed, so nothing before the provider steps can fail on it.
    private function provider(SessionRecording $recording): RecordingProviderInterface
    {
        return $this->provider ??= app(RecordingProviders::class)->forRecording($recording);
    }
}
