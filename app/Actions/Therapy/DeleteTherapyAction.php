<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Actions\Recording\EndSessionRecordingsAction;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GroupTherapyDTO;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Models\SessionRecording;

class DeleteTherapyAction extends Action
{
    public function execute(CreateTherapyDTO|GroupTherapyDTO $dto)
    {
        $therapy = $dto::class == GroupTherapyDTO::class ? $dto->groupTherapy : $dto->therapy;

        $therapy->endSessions();

        $therapy->starreable()->delete();

        $therapy->delete();

        // SCRUM-491 (review H1/M1): deleting a therapy deletes every recording of its sessions (deleted sessions'
        // too) -- queued after commit, never gated on recording being on; the reconciler is the backstop.
        SessionRecording::query()
            ->whereHas('session', fn ($query) => $query->where('for_type', $therapy::class)->where('for_id', $therapy->id))
            ->distinct()
            ->pluck('session_id')
            ->each(fn (int $sessionId) => EndSessionRecordingsAction::queue($sessionId, SessionRecordingDeletionReasonEnum::therapy_deleted));

        // TODO dispatch event to frontend

        return $therapy->refresh();
    }
}
