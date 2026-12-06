<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\CreateTherapyDTO;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\TherapyCreationDataIsNotValidException;
use App\Models\User;

// SCRUM-500 (TT-4.43b): turning "open to offers" on, at creation or on an update -- checked only when it is being turned
// on, so resending an unchanged setting is never refused. Refused for a help chat or an ended therapy (both are refused
// earlier on the update path too; checked here so the rule stands on its own), and for a minor client without an active
// guardian (the user's decision: a guardian must be there to be told, and to turn it off). An actual guardian, not a
// safeguarding exception standing in for one (User::lacksGuardianCover()). One message for all of them.
// $fresh: on an update, under the therapy's row lock (TherapyService), the guardianships re-read as a locking read.
class EnsureCanOpenTherapyToOffersAction extends Action
{
    public const REFUSED = 'This therapy can\'t be opened to offers right now.';

    // Whether $dto turns it on (false on create when it isn't asked for, and on an update when it is already on).
    public static function turnsOn(CreateTherapyDTO $dto): bool
    {
        return $dto->openToOffers === true && ! $dto->therapy?->open_to_offers;
    }

    public function execute(CreateTherapyDTO $dto, bool $fresh = false): void
    {
        if (! self::turnsOn($dto)) {
            return;
        }

        $therapy = $dto->therapy;
        $client = $therapy ? $therapy->addedby : $dto->user;

        $refused = ! $client instanceof User
            || ($therapy && ($therapy->isHelpChat() || $therapy->status === TherapyStatusEnum::ended->value))
            || $client->lacksGuardianCover($fresh);

        if ($refused) {
            throw new TherapyCreationDataIsNotValidException(self::REFUSED, 422);
        }
    }
}
