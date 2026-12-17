<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-491 (the user's decision 2026-12-04): the administrator's therapies list, so a therapy can be deleted from the
// admin area. One kind at a time (individual or group), newest first, 20 a page (SCRUM-555: AdminListFilters, with a
// status filter). Only what the People pages already
// show of a person -- their username -- and never anything said in the therapy. Masked the way the therapy's own page
// masks it (security review):
// - a private therapy's name isn't shown (a neutral "Private therapy #id" instead) and name search only finds public
//   ones -- an administrator opens a private therapy to see it, which records an admin content read;
// - an anonymous individual therapy's client is neither shown nor searchable;
// - a group's creator is hidden whenever the group page hides them (GroupTherapy::isMaskedToOthers: an anonymous
//   group, or their own anonymous membership), and the creator search never matches such a group.
// Quick help chats aren't listed (they are only ever handled as help chats, and can't be deleted as therapies).
class GetTherapiesForAdminAction extends Action
{
    public const INDIVIDUAL = 'individual';

    public const GROUP = 'group';

    // SCRUM-555: each status => its label (the same for both kinds).
    public static function statuses(): array
    {
        return AdminListFilters::enumOptions(TherapyStatusEnum::cases(), fn (TherapyStatusEnum $status) => self::statusLabel($status->value));
    }

    public function execute(User $viewer, string $type, AdminListFilters $list): LengthAwarePaginator
    {
        $query = $type === self::GROUP ? $this->groups($list->search) : $this->individuals($list->search);

        return $list->paginate($query->when($list->status, fn ($query, $status) => $query->where('status', $status))->latest('id'))
            ->through(fn (Therapy|GroupTherapy $therapy) => $this->row($therapy, $viewer));
    }

    private function individuals(?string $search): Builder
    {
        return Therapy::query()
            ->withoutHelpChats()
            ->with(['addedby', 'counsellor.user'])
            ->when($search, fn ($query) => $query->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('public', true)->whereContains(['name'], $search))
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
                ->where(fn ($query) => $query->where('public', true)->whereContains(['name'], $search))
                // A person who created the group: only where the group page shows them (not anonymous, and no
                // anonymous membership of their own).
                ->orWhere(fn ($query) => $query
                    ->where('anonymous', false)
                    ->whereHasMorph('addedby', [User::class], fn ($people) => AdminSearch::person($people, $search))
                    ->whereNotExists(fn ($memberships) => $memberships
                        ->from('group_therapy_user')
                        ->whereColumn('group_therapy_user.group_therapy_id', 'group_therapies.id')
                        ->whereColumn('group_therapy_user.user_id', 'group_therapies.addedby_id')
                        ->whereNull('group_therapy_user.left_at')
                        ->where('group_therapy_user.anonymous', true)))
                ->orWhereHasMorph('addedby', [Counsellor::class], fn ($counsellors) => $counsellors
                    ->whereHas('user', fn ($people) => AdminSearch::person($people, $search)))));
    }

    private function row(Therapy|GroupTherapy $therapy, User $viewer): array
    {
        $individual = $therapy instanceof Therapy;
        $owner = $therapy->addedby instanceof Counsellor ? $therapy->addedby->user : $therapy->addedby;
        $ownerHidden = ! $individual && $therapy->addedby instanceof User && $therapy->isMaskedToOthers($therapy->addedby);

        return [
            'id' => $therapy->id,
            'type' => $individual ? self::INDIVIDUAL : self::GROUP,
            // Private: shown as "Private therapy #id" by the page.
            'name' => $therapy->public ? $therapy->name : null,
            'nameHidden' => ! $therapy->public,
            'status' => $therapy->status,
            'statusLabel' => self::statusLabel($therapy->status),
            'createdAt' => $therapy->created_at?->toIso8601String(),
            // Individual: the client (hidden when anonymous) and the counsellor. Group: whoever created it (hidden when
            // the group page hides them).
            'clientHidden' => $individual && (bool) $therapy->anonymous,
            'client' => $individual && ! $therapy->anonymous ? $owner?->username : null,
            'counsellor' => $individual ? $therapy->counsellor?->user?->username : null,
            'ownerHidden' => $ownerHidden,
            'owner' => $individual || $ownerHidden ? null : $owner?->username,
            // Security review M1: anyone too close to oversee it -- a participant, a guardian of its client or a
            // member... An administrator who is can still delete it, but not its recordings "now" (DeleteTherapyAction).
            'viewerTakesPart' => (bool) $therapy->involvesInOversight($viewer),
            'url' => $individual ? route('therapies.get', ['therapyId' => $therapy->id]) : route('group.therapies.get', ['groupTherapyId' => $therapy->id]),
        ];
    }

    private static function statusLabel(?string $status): string
    {
        return match (TherapyStatusEnum::tryFrom((string) $status)) {
            TherapyStatusEnum::pending => __('therapy.admin.statuses.pending'),
            TherapyStatusEnum::in_session => __('therapy.admin.statuses.in_session'),
            TherapyStatusEnum::ended => __('therapy.admin.statuses.ended'),
            default => (string) $status,
        };
    }
}
