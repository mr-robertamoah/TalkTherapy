<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Actions\Recording\EndSessionRecordingsAction;
use App\DTOs\CreateSessionDTO;

class DeleteSessionAction extends Action
{
    public function execute(CreateSessionDTO $createSessionDTO)
    {
        $createSessionDTO->session->starreable()->delete();

        $createSessionDTO->session->delete();

        // SCRUM-491 (review H1/M1): a deleted session's recording stops (queued, after commit).
        EndSessionRecordingsAction::queue($createSessionDTO->session->id);

        // TODO dispatch event to frontend

        return $createSessionDTO->session->refresh();
    }
}
