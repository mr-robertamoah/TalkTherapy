<?php

namespace App\Actions;

use App\Exceptions\AddedbyIsInvalidException;
use App\Models\Counsellor;
use MrRobertAmoah\DTO\BaseDTO;

// Who a new record is added by: the signed-in person themselves, or their own counsellor profile. SCRUM-587 (M3, security
// re-review F1): an administrator used to pass any account here -- a discussion, report, link, case, post or testimonial
// "added by" someone else, their own counsellor or a ward included. No flow in the app adds on someone's behalf, so the
// rule is the same for everyone.
class EnsureAddedbyIsValidAction extends Action
{
    public function execute(BaseDTO $dto, ?string $errorMessage = null, bool $force = false)
    {
        if (is_null($dto->addedby) && ! $force) {
            return;
        }

        if (is_null($dto->addedby) && $force) {
            throw new AddedbyIsInvalidException($errorMessage ?: 'Data on added by is required to perform this action.', 422);
        }

        // Nobody signed in can't act as an account (it used to fail on null here instead).
        if (is_null($dto->user)) {
            throw new AddedbyIsInvalidException($errorMessage ?: 'Data on added by is not valid to perform this action.', 422);
        }

        if ($dto->user->is($dto->addedby)) {
            return;
        }

        if ($dto->addedby::class == Counsellor::class && $dto->user->is($dto->addedby->user)) {
            return;
        }

        throw new AddedbyIsInvalidException($errorMessage ?: 'Data on added by is not valid to perform this action.', 422);
    }
}
