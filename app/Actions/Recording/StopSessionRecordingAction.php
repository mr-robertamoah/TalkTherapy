<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingStatusEnum;
use App\Jobs\CopyInSessionRecordingJob;
use App\Models\SessionRecording;
use App\Services\Recording\RecordingProviders;

// SCRUM-490 (TT-3.4c): stops a recording (StopSessionRecordingJob runs it; withdrawal and the session ending use it,
// TT-3.4d). Every status change is a conditional update and no database transaction is open while the provider is
// called.
//
// Records that a stop was asked for (stop_requested_at) first, whatever the status: a recording still being asked
// for is not_recorded, one still starting is stopped by the start itself when the provider answers
// (StartSessionRecordingAction), and a running one goes recording -> stopping -> provider stop -> processing. A
// provider failure leaves it stopping and throws, so the job retries; the reconciler picks up any left there.
//
// Deliberately NOT gated on SessionRecordingFeature::isOn() or the eligibility gate, unlike the start: stopping is
// the safe direction, and it is needed exactly when those stop holding (recording switched off, the session ended).
//
// SCRUM-493 (TT-3.4f): reaching processing queues the copy-in (CopyInSessionRecordingJob).
class StopSessionRecordingAction extends Action
{
    public function execute(SessionRecording $recording): void
    {
        SessionRecording::query()
            ->whereKey($recording->id)
            // Not processing: that one has already stopped.
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(SessionRecordingStatusEnum::stoppable()))
            ->whereNull('stop_requested_at')
            ->update(['stop_requested_at' => now()]);

        $recording->refresh();

        if ($recording->transition([SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::consenting], SessionRecordingStatusEnum::not_recorded)) {
            return;
        }

        // Only a running recording moves here; a stopping one (a retry, or the reconciler) is asked again below.
        $recording->transition([SessionRecordingStatusEnum::recording], SessionRecordingStatusEnum::stopping);

        if ($recording->status !== SessionRecordingStatusEnum::stopping) {
            return;
        }

        app(RecordingProviders::class)->forRecording($recording)->stop($recording);

        // SCRUM-493 (TT-3.4f): stopped and kept -- the copy-in fetches the file once the provider has finished it.
        if ($recording->transition([SessionRecordingStatusEnum::stopping], SessionRecordingStatusEnum::processing)) {
            CopyInSessionRecordingJob::dispatchFor($recording->id);
        }
    }
}
