<?php

namespace App\Actions\Link;

use App\Actions\Action;
use App\DTOs\CreateLinkDTO;
use App\Exceptions\LinkException;
use App\Support\OrganizationsFeature;

class EnsureLinkExistsAction extends Action
{
    public function execute(CreateLinkDTO $createLinkDTO)
    {
        // SCRUM-600: an organisation join link works as if it weren't there while organisations are switched off.
        if (
            $createLinkDTO->link && ! OrganizationsFeature::hides($createLinkDTO->link->type)
        ) {
            return;
        }

        throw new LinkException('The link was not found.', 422);
    }
}
