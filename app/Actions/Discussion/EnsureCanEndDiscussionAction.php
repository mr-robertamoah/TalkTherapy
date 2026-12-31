<?php

namespace App\Actions\Discussion;

use App\Actions\Action;
use App\DTOs\CreateDiscussionDTO;
use App\Exceptions\DiscussionException;
use App\Support\AdminAuthority;

class EnsureCanEndDiscussionAction extends Action
{
    public function execute(CreateDiscussionDTO $createDiscussionDTO)
    {
        // SCRUM-343: authorize before the state check below, which names the discussion.
        if (! $createDiscussionDTO->discussion->isManageableBy($createDiscussionDTO->user)) {
            throw DiscussionException::notAllowed();
        }

        if (! AdminAuthority::over($createDiscussionDTO->user, $createDiscussionDTO->discussion) && ! now()->greaterThan($createDiscussionDTO->discussion->end_time)) {
            throw new DiscussionException('You can only end this discussion once its end time has passed.', 422);
        }
    }
}
