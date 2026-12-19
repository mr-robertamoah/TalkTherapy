<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Actions\Admin\NotifyUninvolvedAdminsAction;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\OrganizationPayoutAccountAwaitingReviewNotification;

// SCRUM-544/553: tells every platform administrator who doesn't help run the organisation (they couldn't review it --
// ReviewOrganizationPayoutAccountAction) that its payout account waits for review: added or changed
// (SetOrganizationPayoutAccountAction), or sent back by an identity or roster change. Best effort: a failure is
// reported, never thrown.
class NotifyPlatformAdminsOfPayoutAccountReviewAction extends Action
{
    public function execute(Organization $organization, OrganizationPayoutAccountAwaitingReviewNotification $notification): void
    {
        $runsIt = $organization->admins()->pluck('users.id')->all();

        NotifyUninvolvedAdminsAction::new()->execute(
            fn (User $admin) => in_array($admin->id, $runsIt, true),
            $notification,
            about: 'an organisation payout account awaiting review',
        );
    }
}
