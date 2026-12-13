<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Exceptions\OrganizationException;
use App\Models\User;

// SCRUM-526: the admin organisation list and page -- any platform administrator (the same rule as the queue's
// organisation verification, which every administrator reviews). Checked inside the actions as well as by the `admin`
// route middleware and the controller, so a caller that skips those can't read an organisation's legal details.
class EnsureCanReviewOrganizationsAction extends Action
{
    public function execute(?User $user): void
    {
        if (is_null($user) || $user->isNotAdmin()) {
            throw new OrganizationException('You are not authorized to review organisations.', 403);
        }
    }
}
