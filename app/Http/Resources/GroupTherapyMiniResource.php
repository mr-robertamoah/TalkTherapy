<?php

namespace App\Http\Resources;

use App\Enums\ConstantsEnum;
use App\Models\Counsellor;
use App\Support\NarrowUserProjection;
use App\Support\PreferenceRanking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GroupTherapyMiniResource extends JsonResource
{
    private bool $narrowUsers = false;

    // SCRUM-388: the people in it as NarrowUserProjection::of() (no dob, gender or
    // country) -- for admin queue rows every administrator sees.
    public function withNarrowUsers(): static
    {
        $this->narrowUsers = true;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $isAnonymous = $this->addedByUserIsMaskedFor($user);
        // SCRUM-602: an outsider sees a client creator as "Member" (a counsellor creator stays named).
        $asMember = ! $isAnonymous && $this->addedby_type !== Counsellor::class && $this->showsPeopleAsMembersTo($user);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'public' => $this->public,
            'anonymous' => $this->anonymous,
            // SCRUM-443: the join dialog says an in-person group is for adults (and warns an anonymous one).
            'allowInPerson' => (bool) $this->allow_in_person,
            'allowAnyone' => $this->allow_anyone,
            'userId' => $isAnonymous || $asMember
                ? null
                : ($this->addedby_type == Counsellor::class
                    ? $this->addedby?->user_id
                    : $this->addedby?->id),
            'addedby' => match (true) {
                $this->addedby_type == Counsellor::class => $this->narrowUsers ? (new CounsellorMiniResource($this->addedby))->withNarrowUser() : new CounsellorMiniResource($this->addedby),
                // SCRUM-345: never the real id (see GroupTherapyResource).
                $isAnonymous => ['id' => null, 'fullName' => ConstantsEnum::anonymousUserLabel->value],
                $asMember => $this->resource::memberView(),
                default => $this->narrowUsers ? NarrowUserProjection::of($this->addedby) : new UserMiniResource($this->addedby),
            },
            'counsellorsCount' => $this->counsellorsCount,
            'about' => $this->about,
            'sessionsHeld' => $this->sessionsHeld,
            'createdAt' => $this->created_at->diffForHumans(),
            // SCRUM-288: the viewer's own state only (memoised on the request's user).
            'viewerAccessPaused' => $this->pauseStateFor($user, counterparty: false)['viewer'],
            // SCRUM-113/114: on the Home and Public lists -- status and places, the viewer's button
            // (ResolveTherapyCardStateAction) and whether it matched their preferences (never how).
            'status' => $this->status,
            'statusLabel' => $this->getStatusLabel(),
            'maxUsers' => $this->max_users,
            ...($this->resource->viewerCard ? [
                // SCRUM-394: the same name as the full and preview resources.
                'membersCount' => $this->resource->relationLoaded('users') ? $this->users->count() : null,
                'viewer' => [...$this->resource->viewerCard, 'matchesPreferences' => (int) $this->resource->getAttribute(PreferenceRanking::COLUMN) > 0],
            ] : []),
            // SCRUM-180: only for its client, and only when an organisation pays (ResolveTherapySponsorAction) --
            // for anyone else the key isn't there.
            ...($this->resource->viewerSponsor ? ['sponsor' => $this->resource->viewerSponsor] : []),
            // SCRUM-595: whether it accepts members whose organisation pays for their place (GroupTherapy::
            // sponsoredMembersState) -- what a counsellor invited to it sees before joining.
            'sponsoredMembers' => $this->resource->sponsoredMembersState(),
        ];
    }
}
