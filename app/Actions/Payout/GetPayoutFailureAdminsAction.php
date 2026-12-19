<?php

namespace App\Actions\Payout;

use App\Actions\Action;
use App\Models\User;
use Illuminate\Support\Collection;

// SCRUM-553 (code review 5 / security L4): who hears of a failed payout -- two platform administrators, chosen at random
// (AppService::alertAdminsOfFailedJob's convention), never one involved: the counsellor paid (RecordCounsellorPayoutStatusAction)
// or someone who helps run the organisation paid (RecordOrganizationPayoutStatusAction). Never a suspended administrator
// (User::scopeWhereAdmin).
class GetPayoutFailureAdminsAction extends Action
{
    public const HOW_MANY = 2;

    /**
     * @param  array<int, int>  $excludeUserIds
     * @return Collection<int, User>
     */
    public function execute(array $excludeUserIds = []): Collection
    {
        return User::query()
            ->whereAdmin()
            ->when($excludeUserIds !== [], fn ($query) => $query->whereNotIn('users.id', $excludeUserIds))
            ->inRandomOrder()
            ->limit(self::HOW_MANY)
            ->get()
            ->unique('id')
            ->values();
    }
}
