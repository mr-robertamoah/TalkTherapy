<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Actions\Recording\EndSessionRecordingsAction;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GroupTherapyDTO;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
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
        // administrator.
        $adminDeletesNow = $dto instanceof CreateTherapyDTO && $dto->deleteRecordingsNow && $dto->user?->isAdmin();
        $reason = $adminDeletesNow ? SessionRecordingDeletionReasonEnum::admin_deleted : SessionRecordingDeletionReasonEnum::therapy_deleted;

        $sessionIds = SessionRecording::query()
            ->whereHas('session', fn ($query) => $query->where('for_type', $therapy::class)->where('for_id', $therapy->id))
            ->where('status', '!=', SessionRecordingStatusEnum::deleted->value)
            ->distinct()
            ->pluck('session_id');

        $sessionIds->each(fn (int $sessionId) => EndSessionRecordingsAction::queue($sessionId, $reason));

        if ($adminDeletesNow && $sessionIds->isNotEmpty()) {
            Log::notice('An administrator deleted a therapy\'s session recordings with the therapy.', [
                'admin_user_id' => $dto->user->id, 'therapy_id' => $therapy->id, 'session_ids' => $sessionIds->all(),
            ]);
        }

        // TODO dispatch event to frontend

        return $therapy->refresh();
    }
}
