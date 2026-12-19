<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\OrganizationDTO;
use App\Exceptions\OrganizationException;
use App\Models\Organization;

// SCRUM-553: an organisation's legal identity -- its legal name and registration number -- is what a platform
// administrator checks a payout account against, so only an OWNER may change it (any admin may still edit the rest of
// the profile). Sending the current value again (the edit form sends every field) is not a change. Run by
// OrganizationService::updateOrganization() and again by UpdateOrganizationAction under the organisation's lock.
class EnsureCanChangeOrganizationIdentityAction extends Action
{
    public const IDENTITY_FIELDS = ['legal_name' => 'legalName', 'registration_number' => 'registrationNumber'];

    public const MESSAGE = "Only an owner can change the organisation's legal name or registration number.";

    /**
     * @return array<int, string> the identity columns this update would change (none means nothing to check)
     */
    public function execute(OrganizationDTO $dto, ?Organization $organization = null): array
    {
        $organization ??= $dto->organization;
        $changed = self::changedFields($dto, $organization);

        if ($changed !== [] && (is_null($dto->user) || ! $organization->isOwnedBy($dto->user))) {
            throw new OrganizationException(self::MESSAGE, 403);
        }

        return $changed;
    }

    /**
     * The identity columns this update would change.
     *
     * @return array<int, string>
     */
    public static function changedFields(OrganizationDTO $dto, Organization $organization): array
    {
        return collect(self::IDENTITY_FIELDS)
            ->filter(fn (string $property, string $column) => ! is_null($dto->{$property}) && $dto->{$property} !== $organization->{$column})
            ->keys()
            ->values()
            ->all();
    }
}
