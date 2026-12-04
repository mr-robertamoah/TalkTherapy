<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Contracts\RecordingProviderInterface;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Services\Recording\RecordingProviders;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

// SCRUM-490 (TT-3.4c): the one delete path for a recording -- withdrawal, a participant's delete, the retention sweep,
// account erasure (TT-3.4d/f) and a stop that came while starting all go through here. Never asks
// SessionRecordingFeature::isOn(): deleting must work with recording switched off.
//
// In order: a recording still running at the provider is told to stop; our copy goes from the disk (a failure there
// throws, and the row is left as it was); the row becomes the deleted tombstone (the first reason wins); then the
// provider's copy is deleted and provider_deleted_at recorded. A provider that can't delete it yet (still finishing,
// or Daily's id not learned yet) is logged, not thrown: the row is already deleted for everyone, and the reconciler
// deletes the provider's copy later. Safe to run again: it only redoes what isn't done.
class DeleteSessionRecordingAction extends Action
{
    public function execute(SessionRecording $recording, SessionRecordingDeletionReasonEnum $reason): SessionRecording
    {
        $recording->refresh();
        $provider = app(RecordingProviders::class)->forRecording($recording);

        if (in_array($recording->status, [SessionRecordingStatusEnum::starting, SessionRecordingStatusEnum::recording, SessionRecordingStatusEnum::stopping], true)) {
            rescue(fn () => $provider->stop($recording), report: false);
        }

        if ($recording->disk && $recording->path) {
            Storage::disk($recording->disk)->delete($recording->path);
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

        // Our copy is gone whichever call deleted the row.
        if ($recording->path) {
            $recording->forceFill(['path' => null])->save();
        }

        $this->deleteProviderCopy($recording, $provider);

        return $recording;
    }

    private function deleteProviderCopy(SessionRecording $recording, RecordingProviderInterface $provider): void
    {
        if ($recording->provider_deleted_at || (! $recording->provider_recording_id && ! $recording->provider_instance_id)) {
            return;
        }

        try {
            $provider->deleteProviderCopy($recording);
        } catch (Throwable $exception) {
            Log::warning('A deleted session recording\'s provider copy could not be deleted yet; the reconciler will retry.', [
                'session_recording_id' => $recording->id,
                'error' => class_basename($exception),
            ]);

            return;
        }

        $recording->forceFill(['provider_deleted_at' => now()])->save();
    }
}
