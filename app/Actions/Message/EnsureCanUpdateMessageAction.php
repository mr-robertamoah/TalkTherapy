<?php

namespace App\Actions\Message;

use App\Actions\Action;
use App\DTOs\CreateMessageDTO;
use App\Exceptions\MessageException;
use App\Models\Discussion;
use App\Models\Session;
use App\Support\AdminAuthority;

class EnsureCanUpdateMessageAction extends Action
{
    public function execute(CreateMessageDTO $createMessageDTO)
    {
        if (
            // SCRUM-587: an administrator only where they oversee the message's therapy or group (a discussion's: its
            // therapy's) -- never their own care.
            ($createMessageDTO->user && AdminAuthority::over($createMessageDTO->user, self::careOf($createMessageDTO->message->for))) ||
            (
                $createMessageDTO->message->from->is($createMessageDTO->user) ||
                $createMessageDTO->message->from->is($createMessageDTO->user->counsellor)
            )
        ) {
            return;
        }

        throw new MessageException('You are not authorized to update this message.', 422);
    }

    private static function careOf(mixed $for): Session|Discussion|null
    {
        return $for instanceof Session || $for instanceof Discussion ? $for : null;
    }
}
