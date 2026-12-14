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

    // SCRUM-532: for the counsellor's other private pages (earnings and payouts history).
    public const NOT_OWN = 'Only this counsellor can see this.';

    public function execute(?User $user, string|int|null $counsellorId): Counsellor
    {
        // What the settings page's CounsellorResource reads, in one go.
        return self::ownCounsellorOrFail($user, $counsellorId, self::NOT_YOURS)->loadMissing(['pricings', 'cases', 'languages', 'religions', 'profession']);
    }

    // SCRUM-532: the same 404/403 without loading the profile -- for the counsellor's other private pages (their
    // earnings and payouts history).
    public static function ownCounsellorOrFail(?User $user, string|int|null $counsellorId, string $notYours = self::NOT_OWN): Counsellor
    {
        $counsellor = is_null($counsellorId) ? null : Counsellor::query()->find($counsellorId);

        if (is_null($counsellor)) {
            throw new CannotUpdateCounsellorException(self::NOT_FOUND, 404);
        }

        if (is_null($user) || (int) $counsellor->user_id !== (int) $user->id) {
            throw new CannotUpdateCounsellorException($notYours, 403);
        }

        return $counsellor;
    }
}
