<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\CreateTherapyDTO;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\TherapyCreationDataIsNotValidException;
use App\Exceptions\TherapyException;
use App\Models\User;

// SCRUM-500 (TT-4.43b): turning "open to offers" or "show my story to offering counsellors" on, at creation or on an
// update -- checked only when one is being turned on, so resending an unchanged setting is never refused. Turning either
// off is never refused here.
//  - Only the client turns either on (review M2): an administrator (who may edit a therapy) or anyone else may only turn
//    them off -- the generic refusal.
//  - While the client's guardian has turned offers off (Therapy::offersBlockedByGuardian(), the user's decision D6, only
//    while the client is a minor), neither can be turned on: the guardian lifts it. Nor (D7) can the therapy be made
//    public -- a public therapy takes offers too. By anyone: the guardian's block is about the therapy.
//  - Open to offers is refused for a help chat, an ended therapy or one that already has a counsellor (review nit 3: it
//    would change nothing), and for a minor client without an actual active guardian (the user's decision: a guardian
//    must be there to be told and to turn it off; a safeguarding exception doesn't stand in -- User::lacksGuardianCover()).
// $fresh: on an update, under the therapy's row lock (TherapyService), the guardianships re-read as a locking read.
class EnsureCanOpenTherapyToOffersAction extends Action
{
    public const REFUSED = 'This therapy can\'t be opened to offers right now.';

    public const BLOCKED_BY_GUARDIAN = 'Your guardian has turned offers off for this therapy, so it can\'t be opened to offers or made public. They can allow it again from the therapy\'s page.';

    // Whether $dto turns open to offers on (on create when asked for; on an update when it is off now).
    public static function turnsOn(CreateTherapyDTO $dto): bool
    {
        return $dto->openToOffers === true && ! $dto->therapy?->open_to_offers;
    }

    public static function turnsOnStory(CreateTherapyDTO $dto): bool
    {
        return $dto->offersShowStory === true && ! $dto->therapy?->offers_show_story;
    }

    public function execute(CreateTherapyDTO $dto, bool $fresh = false): void
    {
        // D7: made public while the guardian's block stands.
        if ($dto->public === true && $dto->therapy && ! $dto->therapy->public && $dto->therapy->offersBlockedByGuardian()) {
            throw new TherapyCreationDataIsNotValidException(self::BLOCKED_BY_GUARDIAN, 422);
        }

        $opens = self::turnsOn($dto);

        if (! $opens && ! self::turnsOnStory($dto)) {
            return;
        }

        $therapy = $dto->therapy;
        $client = $therapy ? $therapy->addedby : $dto->user;

        if (! $client instanceof User || ! $dto->user || ! $client->is($dto->user)) {
            throw TherapyException::notAllowed();
        }

        if ($therapy?->offersBlockedByGuardian()) {
            throw new TherapyCreationDataIsNotValidException(self::BLOCKED_BY_GUARDIAN, 422);
        }

        if (! $opens) {
            return;
        }

        $refused = ($therapy && ($therapy->isHelpChat() || $therapy->status === TherapyStatusEnum::ended->value || ! is_null($therapy->counsellor_id)))
            || $client->lacksGuardianCover($fresh);

        if ($refused) {
            throw new TherapyCreationDataIsNotValidException(self::REFUSED, 422);
        }
    }
}
