<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

// SCRUM-491 (the user's decision 2026-12-04): the administrator's therapies list, so a therapy can be deleted from the
// admin area. One kind at a time (individual or group), newest first, 15 a page. Only what the People pages already
// show of a person -- their username -- and never anything said in the therapy. An anonymous individual therapy's
// client is neither shown nor searchable (the page would otherwise tie them to it); quick help chats aren't listed
// (they are only ever handled as help chats, and can't be deleted as therapies).
class GetTherapiesForAdminAction extends Action
{
    public const PER_PAGE = 15;

    public const INDIVIDUAL = 'individual';

    public const GROUP = 'group';

    public function execute(User $viewer, string $type, ?string $search): LengthAwarePaginator
    {
        $query = $type === self::GROUP ? $this->groups($search) : $this->individuals($search);

        return $query->latest('id')->paginate(self::PER_PAGE)->withQueryString()
            ->through(fn (Therapy|GroupTherapy $therapy) => $this->row($therapy, $viewer));
    }

    private function individuals(?string $search): Builder
    {
        return Therapy::query()
            ->withoutHelpChats()
            ->with(['addedby', 'counsellor.user'])
            ->when($search, fn ($query) => $query->where(fn ($query) => $query
                ->whereContains(['name'], $search)
                ->orWhere(fn ($query) => $query
                    ->where('anonymous', false)
                    ->whereHasMorph('addedby', [User::class], fn ($people) => AdminSearch::person($people, $search)))
                ->orWhereHas('counsellor.user', fn ($people) => AdminSearch::person($people, $search))));
    }

    private function groups(?string $search): Builder
    {
        return GroupTherapy::query()
            ->with('addedby')
            ->when($search, fn ($query) => $query->where(fn ($query) => $query
                ->whereContains(['name'], $search)
                ->orWhereHasMorph('addedby', [User::class], fn ($people) => AdminSearch::person($people, $search))
                ->orWhereHasMorph('addedby', [Counsellor::class], fn ($counsellors) => $counsellors
                    ->whereHas('user', fn ($people) => AdminSearch::person($people, $search)))));
    }

    private function row(Therapy|GroupTherapy $therapy, User $viewer): array
    {
        $individual = $therapy instanceof Therapy;
        $owner = $therapy->addedby instanceof Counsellor ? $therapy->addedby->user : $therapy->addedby;

        return [
            'id' => $therapy->id,
            'type' => $individual ? self::INDIVIDUAL : self::GROUP,
            'name' => $therapy->name,
            'status' => $therapy->status,
            'createdAt' => $therapy->created_at?->toIso8601String(),
            // Individual: the client (hidden when anonymous) and the counsellor. Group: whoever created it.
            'clientHidden' => $individual && (bool) $therapy->anonymous,
            'client' => $individual && ! $therapy->anonymous ? $owner?->username : null,
            'counsellor' => $individual ? $therapy->counsellor?->user?->username : null,
            'owner' => $individual ? null : $owner?->username,
            // An administrator who takes part can still delete it, but not its recordings "now" (DeleteTherapyAction).
            'viewerTakesPart' => (bool) $therapy->isParticipant($viewer),
            'url' => $individual ? route('therapies.get', ['therapyId' => $therapy->id]) : route('group.therapies.get', ['groupTherapyId' => $therapy->id]),
        ];
    }
}
