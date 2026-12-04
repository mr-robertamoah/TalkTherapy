<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Actions\Recording\EndSessionRecordingsAction;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GroupTherapyDTO;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Support\RecordingComplaintHold;
use Illuminate\Support\Facades\Log;

class DeleteTherapyAction extends Action
{
    public function execute(CreateTherapyDTO|GroupTherapyDTO $dto)
    {
        $therapy = $dto::class == GroupTherapyDTO::class ? $dto->groupTherapy : $dto->therapy;

        $therapy->endSessions();

        $therapy->starreable()->delete();

        $therapy->delete();

        // SCRUM-491 (review H1/M1, then the user's decision 2026-12-04): the recordings of its sessions (deleted
        // sessions' too) are deleted -- queued after commit, never gated on recording being on, the reconciler as the
        // backstop -- except a session's under an open complaint, which are stopped and kept for a short while
        // (EndSessionRecordingsAction, therapy_deleted). An administrator who ticked "Also delete this therapy's
        // recordings now" has them all deleted at once, complaint or not (admin_deleted); the flag counts only from an
        // administrator who takes no part in the therapy (security review L1: one who does can't use their admin role
        // to delete the recording of their own sessions).
        $adminDeletesNow = $this->adminDeletesNow($dto, $therapy);
        $reason = $adminDeletesNow ? SessionRecordingDeletionReasonEnum::admin_deleted : SessionRecordingDeletionReasonEnum::therapy_deleted;

        $recordings = SessionRecording::query()
            ->whereHas('session', fn ($query) => $query->where('for_type', $therapy::class)->where('for_id', $therapy->id))
            ->where('status', '!=', SessionRecordingStatusEnum::deleted->value);
        $sessionIds = (clone $recordings)->distinct()->pluck('session_id');

        // Security review M2: the administrator's choice is recorded on the rows in this request, so the reconciler
        // carries it out even if the queued delete never runs.
        if ($adminDeletesNow && $sessionIds->isNotEmpty()) {
            (clone $recordings)->whereNull('admin_delete_requested_at')->update([
                'admin_delete_requested_at' => now(), 'admin_delete_requested_by' => $dto->user->id,
            ]);
            Log::notice('An administrator deleted a therapy\'s session recordings with the therapy.', [
                'admin_user_id' => $dto->user->id, 'therapy_id' => $therapy->id, 'session_ids' => $sessionIds->all(),
            ]);
        }

        $sessionIds->each(fn (int $sessionId) => EndSessionRecordingsAction::queue($sessionId, $reason));

        // Security review M3: whoever deleted it is told (TherapyController) that a complaint keeps some recordings.
        if ($dto instanceof CreateTherapyDTO) {
            $dto->recordingsKeptForComplaint = ! $adminDeletesNow && $sessionIds->contains(fn (int $sessionId) => RecordingComplaintHold::isHeld($sessionId));
        }

        // TODO dispatch event to frontend

        return $therapy->refresh();
    }

    private function adminDeletesNow(CreateTherapyDTO|GroupTherapyDTO $dto, $therapy): bool
    {
        if (! $dto instanceof CreateTherapyDTO || ! $dto->deleteRecordingsNow || ! $dto->user?->isAdmin()) {
            return false;
        }

        if ($therapy->isParticipant($dto->user)) {
            Log::notice('An administrator who takes part in a therapy asked to delete its recordings with it; ignored.', [
                'admin_user_id' => $dto->user->id, 'therapy_id' => $therapy->id,
            ]);

            return false;
        }

        return true;
    }
}
