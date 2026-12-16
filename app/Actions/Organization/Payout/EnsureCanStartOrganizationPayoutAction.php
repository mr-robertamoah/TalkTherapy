<?php

namespace App\Actions\Organization\Payout;

use App\Actions\Action;
use App\Actions\Organization\EnsureUserIsOrganizationOwnerAction;
use App\DTOs\OrganizationAdminDTO;
use App\Exceptions\OrganizationException;
use App\Exceptions\PayoutException;
use App\Models\Organization;
use App\Models\User;

// SCRUM-545 (P8-5): who may start an organisation's payout -- an OWNER (proposal Q4 option A: admins only see it), or a
// platform administrator on the organisation's behalf (as for counsellors). TriggerOrganizationPayoutAction runs it
// before the transaction and again under the organisation's lock, so an owner demoted meanwhile is refused.
class EnsureCanStartOrganizationPayoutAction extends Action
{
    public function execute(?User $user, ?Organization $organization): void
    {
        if (is_null($user)) {
            throw new OrganizationException('You must be signed in to manage an organization.', 401);
        }

        if ($user->isAdmin()) {
            if (is_null($organization)) {
                throw new PayoutException('Organisation not found.', 404);
            }

            return;
        }

        // The same 403 whether or not the organisation exists (SCRUM-170/178).
        EnsureUserIsOrganizationOwnerAction::new()->execute(OrganizationAdminDTO::new()->fromArray([
            'user' => $user,
            'organization' => $organization,
        ]));
    }
}
