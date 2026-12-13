<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Exceptions\OrganizationException;
use App\Models\Organization;
use App\Models\User;

// SCRUM-519: only the organisation's owners and admins end a membership or a counsellor's affiliation. A membership or
// affiliation that doesn't exist gets the same 403 as one the caller can't manage (SCRUM-170: no id enumeration).
class EnsureUserCanEndOrganizationAffiliationAction extends Action
{
    public const NOT_AUTHORIZED = 'You are not authorized to manage this organization.';

    public function execute(?User $user, ?Organization $organization): void
    {
        if (is_null($user) || is_null($organization) || ! $organization->isAdministeredBy($user)) {
            throw new OrganizationException(self::NOT_AUTHORIZED, 403);
        }
    }
}
