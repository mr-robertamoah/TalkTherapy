<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Contracts\RecordingProviderInterface;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Services\Recording\RecordingProviders;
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
class DeleteSessionRecordingAction extends Action
{
    private ?RecordingProviderInterface $provider = null;

    public function execute(SessionRecording $recording, SessionRecordingDeletionReasonEnum $reason): SessionRecording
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

        if ($recording->disk && $recording->path && ! Storage::disk($recording->disk)->delete($recording->path)) {
            throw new RuntimeException("Session recording {$recording->id}'s file could not be deleted.");
        }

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
            if ($recording->disk && ! Storage::disk($recording->disk)->delete($recording->path)) {
                throw new RuntimeException("Session recording {$recording->id}'s file could not be deleted.");
            }

            $recording->forceFill(['path' => null])->save();
        }

        $this->deleteProviderCopy($recording);

        return $recording;
    }

    // Why a recording stopped while it was starting is deleted: a withdrawal if anyone in the session has withdrawn.
    public static function reasonForStopWhileStarting(int $sessionId): SessionRecordingDeletionReasonEnum
    {
        return SessionRecordingConsent::sessionHasWithdrawal($sessionId)
            ? SessionRecordingDeletionReasonEnum::consent_withdrawn
            : SessionRecordingDeletionReasonEnum::stopped_while_starting;
    }

    private function deleteProviderCopy(SessionRecording $recording): void
    {
        if ($recording->provider_deleted_at || (! $recording->provider_recording_id && ! $recording->provider_instance_id)) {
            return;
        }

        try {
            $this->provider($recording)->deleteProviderCopy($recording);
        } catch (Throwable $exception) {
            Log::warning('A deleted session recording\'s provider copy could not be deleted yet; the reconciler will retry.', [
                'session_recording_id' => $recording->id,
                'error' => class_basename($exception),
            ]);

            return;
        }

        $recording->forceFill(['provider_deleted_at' => now()])->save();
    }

    // Resolved only when needed, so nothing before the provider steps can fail on it.
    private function provider(SessionRecording $recording): RecordingProviderInterface
    {
        return $this->provider ??= app(RecordingProviders::class)->forRecording($recording);
    }
}
