<?php

namespace App\Actions\Counsellor;

use App\Actions\Action;
use App\Exceptions\CannotUpdateCounsellorException;
use App\Models\Counsellor;
use App\Models\User;

// SCRUM-522 (UI-13): the counsellor settings page is its counsellor's alone -- not another counsellor's, not an
// administrator's (they have their own tools), not a guest's. A counsellor that doesn't exist is a 404, one that isn't
// yours a 403.
class GetOwnCounsellorForSettingsAction extends Action
{
    public const NOT_FOUND = 'This counsellor does not exist.';

    public const NOT_YOURS = 'Only this counsellor can see their settings.';

    public function execute(?User $user, string|int|null $counsellorId): Counsellor
    {
        // What the settings page's CounsellorResource reads, in one go.
        return self::own($user, $counsellorId)->loadMissing(['pricings', 'cases', 'languages', 'religions', 'profession']);
    }

    // SCRUM-532: the same 404/403 without loading the profile -- for the counsellor's other private pages (their
    // earnings and payouts history).
    public static function own(?User $user, string|int|null $counsellorId): Counsellor
    {
        $counsellor = is_null($counsellorId) ? null : Counsellor::query()->find($counsellorId);

        if (is_null($counsellor)) {
            throw new CannotUpdateCounsellorException(self::NOT_FOUND, 404);
        }

        if (is_null($user) || (int) $counsellor->user_id !== (int) $user->id) {
            throw new CannotUpdateCounsellorException(self::NOT_YOURS, 403);
        }

        return $counsellor;
    }
}
