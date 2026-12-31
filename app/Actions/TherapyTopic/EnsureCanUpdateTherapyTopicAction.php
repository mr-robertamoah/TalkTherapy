<?php

namespace App\Actions\TherapyTopic;

use App\Actions\Action;
use App\DTOs\CreateTherapyTopicDTO;
use App\Exceptions\TherapyTopicException;
use App\Models\GroupTherapy;
use App\Models\Therapy;
use App\Support\AdminAuthority;

class EnsureCanUpdateTherapyTopicAction extends Action
{
    public function execute(CreateTherapyTopicDTO $createTherapyTopicDTO)
    {
        if (
            AdminAuthority::over($createTherapyTopicDTO->user, self::careOf($createTherapyTopicDTO)) ||
            (bool) $createTherapyTopicDTO->therapyTopic->counsellor?->user?->is($createTherapyTopicDTO->user)
        ) {
            return;
        }

        throw TherapyTopicException::notAllowed();
    }

    private static function careOf(CreateTherapyTopicDTO $dto): Therapy|GroupTherapy|null
    {
        $topicable = $dto->therapyTopic?->topicable;

        return $dto->therapy ?? ($topicable instanceof Therapy || $topicable instanceof GroupTherapy ? $topicable : null);
    }
}
