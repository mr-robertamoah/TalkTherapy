<?php

namespace App\Actions\Message;

use App\Actions\Action;
use App\DTOs\CreateMessageDTO;
use App\Exceptions\MessageException;
use App\Models\Session;
use App\Models\TherapyTopic;

// SCRUM-603: a message's topic must be one of its own therapy's or group's topics. topicId used to be checked only for
// existing, so a message (a case discussion's included) could be tagged with any therapy's topic. Only a message on a
// session has a topic at all: the topic must belong to the therapy or group that session is for. On an update the
// conversation is the message's own (it never moves; MessageController passes it as `for`).
class EnsureMessageTopicBelongsToItsTherapyAction extends Action
{
    public const MESSAGE = 'You can only tag a message with a topic of its own therapy.';

    public function execute(CreateMessageDTO $createMessageDTO): void
    {
        $topic = $createMessageDTO->therapyTopic;

        if (! $topic) {
            return;
        }

        $for = $createMessageDTO->for ?? $createMessageDTO->message?->for;

        if (! self::belongs($topic, $for)) {
            throw new MessageException(self::MESSAGE, 422);
        }
    }

    // The one rule, also what `messages:clear-mismatched-topics` finds broken in SQL.
    public static function belongs(TherapyTopic $topic, mixed $for): bool
    {
        return $for instanceof Session
            && $for->for_type !== null
            && $topic->topicable_type === $for->for_type
            && (int) $topic->topicable_id === (int) $for->for_id;
    }
}
