<?php

namespace App\Actions\Link;

use App\Actions\Action;
use App\DTOs\CreateLinkDTO;
use App\Exceptions\LinkException;
use App\Support\AdminAuthority;

class EnsureCanUpdateLinkAction extends Action
{
    public function execute(CreateLinkDTO $createLinkDTO)
    {
        if (
            // SCRUM-587 (M3, F3): an administrator, but never on a link of a therapy, group or discussion they're involved
            // in, nor of a guardianship of their own or a ward's.
            AdminAuthority::overLinkSubject($createLinkDTO->user, $createLinkDTO->link->for) ||
            $createLinkDTO->user->is($createLinkDTO->link->addedby) ||
            (
                $createLinkDTO->user->counsellor &&
                $createLinkDTO->user->counsellor->is($createLinkDTO->link->addedby)
            )
        ) {
            return;
        }

        throw new LinkException('The link should be for something and must have a valid type.', 422);
    }
}
