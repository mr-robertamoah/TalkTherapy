<?php

namespace App\Services;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Actions\Therapy\EnsureTherapyCanProceedAction;
use App\Actions\Therapy\EnsureTherapyExistsAction;
use App\Actions\TherapyTopic\CreateTherapyTopicAction;
use App\Actions\TherapyTopic\DeleteTherapyTopicAction;
use App\Actions\TherapyTopic\EnsureCanCreateTherapyTopicAction;
use App\Actions\TherapyTopic\EnsureCanUpdateTherapyTopicAction;
use App\Actions\TherapyTopic\EnsureDataIsValidAction;
use App\Actions\TherapyTopic\EnsureTherapyTopicExistsAction;
use App\Actions\TherapyTopic\UpdateTherapyTopicAction;
use App\DTOs\CreateTherapyTopicDTO;
use App\DTOs\GetTherapyTopicsDTO;
use App\Enums\PaginationEnum;
use App\Http\Resources\TherapyTopicResource;
use App\Models\AdminContentAccess;
use App\Models\GroupTherapy;
use App\Models\Therapy;
use App\Support\AdminAuthority;

class TherapyTopicService extends Service
{
    public function getTherapyTopics(GetTherapyTopicsDTO $getTherapyTopicsDTO)
    {
        $user = $getTherapyTopicsDTO->user;
        $therapy = $getTherapyTopicsDTO->therapy;

        if (! $therapy) {
            return [];
        }

        // SCRUM-74: same null-user-defaults-to-allow bug pattern as SessionService::getSessions()
        // -- this route is intentionally reachable by guests for PUBLIC therapies, so a null
        // $user must still see public topics, but must never fall through to the
        // private/non-participant branch below.
        // SCRUM-587: an administrator lists a private therapy's topics only where they oversee it.
        $isAdmin = $user !== null && AdminAuthority::over($user, $therapy);

        if (! $isAdmin && ! $therapy->public && (! $user || $therapy->isNotParticipant($user))) {
            return [];
        }

        // SCRUM-601: a topic tied only to sessions the strict payment gate keeps from this viewer is left out (before
        // paging): its name can say what is talked about there. A topic with no session, or with one they may read, stays.
        $query = GetGatedSessionIdsForViewerAction::new()->filterTopics($therapy->topics(), $therapy, $user)
            ->when($getTherapyTopicsDTO->name, function ($query) use ($getTherapyTopicsDTO) {
                $query->whereNameLike($getTherapyTopicsDTO->name);
            });

        $topics = $query->latest()->paginate(PaginationEnum::preferencesPagination->value);

        // SCRUM-615 (security review): an administrator listing a private therapy's topic names only because they
        // oversee it -- one row per page fetched, as the session list (RecordAdminContentReadAction skips a participant
        // and a public one).
        if ($isAdmin) {
            RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::TOPIC_LIST, $therapy, $therapy, page: $topics->currentPage());
        }

        return TherapyTopicResource::collection($topics);
    }

    public function createTherapyTopic(CreateTherapyTopicDTO $createTherapyTopicDTO)
    {
        EnsureTherapyExistsAction::new()->execute($createTherapyTopicDTO);

        EnsureCanCreateTherapyTopicAction::new()->execute($createTherapyTopicDTO);

        // SCRUM-363: a suspended counsellor can read topics but not change them.
        EnsureTherapyCanProceedAction::new()->execute($createTherapyTopicDTO->user, $createTherapyTopicDTO->therapy, includeTarget: false);

        EnsureDataIsValidAction::new()->execute($createTherapyTopicDTO);

        $topic = CreateTherapyTopicAction::new()->execute($createTherapyTopicDTO);

        return $topic;
    }

    public function updateTherapyTopic(CreateTherapyTopicDTO $createTherapyTopicDTO)
    {
        EnsureTherapyTopicExistsAction::new()->execute($createTherapyTopicDTO);

        EnsureCanUpdateTherapyTopicAction::new()->execute($createTherapyTopicDTO);

        $this->ensureCounsellorAvailable($createTherapyTopicDTO);

        EnsureDataIsValidAction::new()->execute($createTherapyTopicDTO);

        return UpdateTherapyTopicAction::new()->execute($createTherapyTopicDTO);
    }

    public function deleteTherapyTopic(CreateTherapyTopicDTO $createTherapyTopicDTO)
    {
        EnsureTherapyTopicExistsAction::new()->execute($createTherapyTopicDTO);

        EnsureCanUpdateTherapyTopicAction::new()->execute($createTherapyTopicDTO);

        $this->ensureCounsellorAvailable($createTherapyTopicDTO);

        return DeleteTherapyTopicAction::new()->execute($createTherapyTopicDTO);
    }

    private function ensureCounsellorAvailable(CreateTherapyTopicDTO $dto): void
    {
        $therapy = $dto->therapyTopic?->topicable;

        EnsureTherapyCanProceedAction::new()->execute(
            $dto->user,
            $therapy instanceof Therapy || $therapy instanceof GroupTherapy ? $therapy : null,
            includeTarget: false,
        );
    }
}
