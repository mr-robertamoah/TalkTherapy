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
//    (The copy-in's due-date rule: created_at + retention, the earlier date kept -- review R10.)
// 2. Every one past its due date is deleted through the shared delete path (our copy and the provider's) -- unless an
//    open complaint holds it (RecordingComplaintHold::scopeHolding, the SCRUM-491 rule): then it stays until the
//    complaint closes or the hold's cap (video.recording.complaint_hold_max_days past its due date) is reached, when it
//    goes anyway (logged). Reason retention_expired; a deleted therapy's recording kept for a complaint goes as
//    therapy_deleted, as the reconciler's backstop deletes it (whichever runs first).
// 2b. SCRUM-494 (review 5): a deletion that was deferred (withdrawal_pending_at -- a withdrawal, delete or erasure an
//    open complaint or a suspension held back, SCRUM-491 M1 / SCRUM-493 D4) goes once nothing holds the recording
//    (scopeHolding with holding false, so the cap applies too), reason consent_withdrawn -- the same rule as the
//    reconciler's withdrawnDeleted step, so the privacy policy's promise doesn't depend on RECORDING_RECONCILE_ENABLED.
//    Whichever runs first deletes it; the delete path is idempotent. An administrator's pending delete is left to the
//    reconciler's adminDeleted step (reason admin_deleted).
// 3. Review R1/R2: files a deleted row left behind are deleted again (cleanDeletedFiles() -- files only, the provider's
//    copy is left to the reconciler, N4; recently failed rows too, N1), and temporary downloads
//    older than an hour go (CopyInSessionRecordingAction::pruneTempFiles(), which each copy-in also runs on its host).
class SweepExpiredSessionRecordingsAction extends Action
{
    private const WITH_CONTENT = [SessionRecordingStatusEnum::processing, SessionRecordingStatusEnum::available];

    public function execute(): array
    {
        $counts = ['dueDatesSet' => 0, 'deleted' => 0, 'held' => 0, 'withdrawnDeleted' => 0, 'filesCleaned' => 0, 'tempFilesPruned' => 0, 'errors' => 0];

        SessionRecording::query()
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(self::WITH_CONTENT))
            ->whereNull('expires_at')
            ->lazyById()
            ->each(function (SessionRecording $recording) use (&$counts) {
                CopyInSessionRecordingAction::setDueDate($recording);
                $counts['dueDatesSet'] += $recording->expires_at ? 1 : 0;
            });

        $expired = fn () => SessionRecording::query()
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(self::WITH_CONTENT))
            ->where('expires_at', '<=', now());

        $counts['held'] = RecordingComplaintHold::scopeHolding($expired())->count();

        RecordingComplaintHold::scopeHolding($expired(), holding: false)
            ->lazyById()
            ->each(function (SessionRecording $recording) use (&$counts) {
                $this->delete($recording, $recording->kept_after_therapy_deletion_at
                    ? SessionRecordingDeletionReasonEnum::therapy_deleted
                    : SessionRecordingDeletionReasonEnum::retention_expired, 'deleted', $counts);
            });

        RecordingComplaintHold::scopeHolding(SessionRecording::query()
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(self::WITH_CONTENT))
            ->whereNotNull('withdrawal_pending_at')
            ->whereNull('admin_delete_requested_at'), holding: false)
            ->lazyById()
            ->each(function (SessionRecording $recording) use (&$counts) {
                $this->delete($recording, SessionRecordingDeletionReasonEnum::consent_withdrawn, 'withdrawnDeleted', $counts);
            });

        $this->cleanDeletedFiles($counts);
        $counts['tempFilesPruned'] = CopyInSessionRecordingAction::pruneTempFiles();

        if ($counts['dueDatesSet'] + $counts['deleted'] + $counts['withdrawnDeleted'] + $counts['filesCleaned'] + $counts['tempFilesPruned'] + $counts['errors'] > 0) {
            Log::info('Expired session recordings swept.', $counts);
        }

        return $counts;
    }

    // Through the shared delete path; a failure is counted and logged, and the next sweep retries.
    private function delete(SessionRecording $recording, SessionRecordingDeletionReasonEnum $reason, string $count, array &$counts): void
    {
        // Going although a complaint is still open: the hold reached its cap.
        $capReached = RecordingComplaintHold::isHeld($recording->session_id);

        try {
            DeleteSessionRecordingAction::new()->execute($recording, $reason);
            $counts[$count]++;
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
    }

    // Review R1/R2: the delete path again (it is idempotent and keeps the first reason) for a deleted row whose file a
    // disk failure left behind (path still set), and for rows deleted in the last day -- a copy-in still writing when the
    // row was deleted can leave a file under the recording's prefix after that delete ran.
    private function cleanDeletedFiles(array &$counts): void
    {
        SessionRecording::query()
            ->where('status', SessionRecordingStatusEnum::deleted->value)
            ->where(fn ($query) => $query->whereNotNull('path')->orWhere('deleted_at', '>=', now()->subDay()))
            ->lazyById()
            ->each(function (SessionRecording $recording) use (&$counts) {
                $hadPath = (bool) $recording->path;

                try {
                    // Security re-review N4: files only -- the provider's copy is the reconciler's budgeted step 2.
                    DeleteSessionRecordingAction::new()->execute($recording, $recording->deletion_reason ?? SessionRecordingDeletionReasonEnum::retention_expired, deleteProviderCopy: false);
                    $counts['filesCleaned'] += $hadPath ? 1 : 0;
                } catch (Throwable $exception) {
                    $counts['errors']++;
                    Log::error('A deleted or failed session recording\'s file could not be deleted; the next sweep retries.', [
                        'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                    ]);
                }
            });

        // Security re-review N1: failed rows keep no file of ours either. Bounded to the last two days of failures (the
        // reconciler purges at the moment it fails one; this is the retry), plus any failed row still naming a path.
        SessionRecording::query()
            ->where('status', SessionRecordingStatusEnum::failed->value)
            ->where(fn ($query) => $query->whereNotNull('path')->orWhere('updated_at', '>=', now()->subDays(2)))
            ->lazyById()
            ->each(function (SessionRecording $recording) use (&$counts) {
                $hadPath = (bool) $recording->path;

                try {
                    DeleteSessionRecordingAction::new()->purgeFiles($recording);
                    $counts['filesCleaned'] += $hadPath ? 1 : 0;
                } catch (Throwable $exception) {
                    $counts['errors']++;
                    Log::error('A deleted or failed session recording\'s file could not be deleted; the next sweep retries.', [
                        'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                    ]);
                }
            });
    }
}
