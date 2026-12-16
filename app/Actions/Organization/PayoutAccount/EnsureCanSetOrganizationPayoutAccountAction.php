<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Actions\Organization\EnsureUserIsOrganizationOwnerAction;
use App\DTOs\OrganizationAdminDTO;
use App\Exceptions\PayoutException;
use App\Models\Organization;
use App\Models\User;

// SCRUM-544 (P8-4): who may add or change an organisation's payout account -- an OWNER (not any admin: the money's
// destination is the riskiest thing an organisation sets, provider-organisation-payouts-proposal.md Q2/Q4), of a
// verified provider that hasn't been deleted (Organization::canTakeRevenueShare(), the same rule as agreeing a share).
// SetOrganizationPayoutAccountAction runs it before calling Paystack and again under the organisation's lock.
class EnsureCanSetOrganizationPayoutAccountAction extends Action
{
    public function execute(?User $user, ?Organization $organization): void
    {
        // The same 403 whether or not the organisation exists (SCRUM-170/178): a deleted one is found by nobody but
        // the locked re-check, which then refuses it below.
        EnsureUserIsOrganizationOwnerAction::new()->execute(OrganizationAdminDTO::new()->fromArray([
            'user' => $user,
            'organization' => $organization,
        ]));

        if (! $organization->canTakeRevenueShare()) {
            throw new PayoutException('Only a verified provider organisation can set up a payout account.', 422);
        }
    }
}
