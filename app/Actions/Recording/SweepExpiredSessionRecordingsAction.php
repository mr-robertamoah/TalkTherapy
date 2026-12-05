<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Support\RecordingComplaintHold;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-493 (TT-3.4f): the retention sweep (`recordings:sweep`, hourly). Never asks SessionRecordingFeature::isOn() --
// deleting must work with recording switched off (the SCRUM-489 rule).
//
// 1. Due dates: a recording with content (processing or available) that has no expires_at gets created_at +
//    video.recording.retention_days -- older rows from before the copy-in set one, and any a copy-in hasn't reached --
//    so the hold's cap (which counts from the due date) applies to every recording. Only ever written where it is null:
//    a shortened date (a deleted therapy's recording kept for a complaint) is never replaced.
// 2. Every one past its due date is deleted through the shared delete path (our copy and the provider's) -- unless an
//    open complaint holds it (RecordingComplaintHold::scopeHolding, the SCRUM-491 rule): then it stays until the
//    complaint closes or the hold's cap (video.recording.complaint_hold_max_days past its due date) is reached, when it
//    goes anyway (logged). Reason retention_expired; a deleted therapy's recording kept for a complaint goes as
//    therapy_deleted, as the reconciler's backstop deletes it (whichever runs first).
class SweepExpiredSessionRecordingsAction extends Action
{
    private const WITH_CONTENT = [SessionRecordingStatusEnum::processing, SessionRecordingStatusEnum::available];

    public function execute(): array
    {
        $counts = ['dueDatesSet' => 0, 'deleted' => 0, 'held' => 0, 'errors' => 0];

        $days = (int) config('video.recording.retention_days');

        SessionRecording::query()
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(self::WITH_CONTENT))
            ->whereNull('expires_at')
            ->lazyById()
            ->each(function (SessionRecording $recording) use ($days, &$counts) {
                $counts['dueDatesSet'] += SessionRecording::query()->whereKey($recording->id)->whereNull('expires_at')
                    ->update(['expires_at' => $recording->created_at->copy()->addDays($days)]);
            });

        $expired = fn () => SessionRecording::query()
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(self::WITH_CONTENT))
            ->where('expires_at', '<=', now());

        $counts['held'] = RecordingComplaintHold::scopeHolding($expired())->count();

        RecordingComplaintHold::scopeHolding($expired(), holding: false)
            ->lazyById()
            ->each(function (SessionRecording $recording) use (&$counts) {
                // Going although a complaint is still open: the hold reached its cap.
                $capReached = RecordingComplaintHold::isHeld($recording->session_id);
                $reason = $recording->kept_after_therapy_deletion_at
                    ? SessionRecordingDeletionReasonEnum::therapy_deleted
                    : SessionRecordingDeletionReasonEnum::retention_expired;

                try {
                    DeleteSessionRecordingAction::new()->execute($recording, $reason);
                    $counts['deleted']++;
                } catch (Throwable $exception) {
                    $counts['errors']++;
                    Log::error('An expired session recording could not be deleted; the next sweep retries.', [
                        'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                    ]);

                    return;
                }

                if ($capReached) {
                    Log::notice('A session recording held by an open complaint was deleted: the hold reached its limit.', [
                        'session_recording_id' => $recording->id, 'session_id' => $recording->session_id,
                        'report_ids' => RecordingComplaintHold::openReportIdsFor($recording->session_id),
                    ]);
                }
            });

        if ($counts['dueDatesSet'] + $counts['deleted'] + $counts['errors'] > 0) {
            Log::info('Expired session recordings swept.', $counts);
        }

        return $counts;
    }
}
