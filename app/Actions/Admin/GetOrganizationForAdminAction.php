<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Organization;
use App\Models\User;

// SCRUM-526: one organisation's admin page -- what an administrator needs to decide its verification (legal name,
// registration number, contact details, who runs it) and its billing standing. Its verification requests, newest
// first, with who answered each and why one was rejected.
class GetOrganizationForAdminAction extends Action
{
    public function execute(?User $viewer, Organization $organization): Organization
    {
        EnsureCanReviewOrganizationsAction::new()->execute($viewer);

        return $organization->load([
            'admins',
            'paymentInstrument',
            'latestFailedInvoice',
            'logoFile',
            'sentRequests' => fn ($query) => $query
                ->where('type', RequestTypeEnum::organization->value)
                ->with('respondedBy')
                ->latest('id'),
        ])->loadCount([
            'members as active_members_count' => fn ($query) => $query->where('status', OrganizationMemberStatusEnum::active->value),
            'organizationCounsellors as active_counsellors_count' => fn ($query) => $query->where('status', OrganizationCounsellorStatusEnum::active->value),
        ]);
    }
}
