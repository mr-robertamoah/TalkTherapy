<?php

namespace App\Actions\Request;

use App\Actions\Action;
use App\DTOs\RequestResponseDTO;
use App\Exceptions\RequestNotFoundException;
use App\Support\OrganizationsFeature;

class EnsureRequestExistsAction extends Action
{
    public function execute(RequestResponseDTO $requestResponseDTO)
    {
        // SCRUM-600: an organisation's request can't be answered while organisations are switched off -- as if it
        // weren't there (it is kept, and can be answered again once they are back on).
        if ($requestResponseDTO->request && ! OrganizationsFeature::hides($requestResponseDTO->request->type)) {
            return;
        }

        throw new RequestNotFoundException('Request was not found.', 422);
    }
}
