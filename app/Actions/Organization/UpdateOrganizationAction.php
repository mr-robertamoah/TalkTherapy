<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\FileUploadDTO;
use App\DTOs\OrganizationDTO;
use App\Models\Organization;
use App\Services\FileService;
use Illuminate\Support\Facades\DB;

class UpdateOrganizationAction extends Action
{
    // Affiliation/membership-in-progress guards (blocking a role-flag toggle while
    // organization_counsellors/organization_members rows of that type exist) belong here once
    // TT-6.4a/TT-6.3 introduce those tables -- deliberately not built yet, this ticket only
    // has the org entity itself to guard against.
    //
    // SCRUM-553: the profile is written in a transaction that locks the organisation's row first (before any plain
    // read). Under that lock the owner-only rule for the legal name and registration number is checked again (an owner
    // demoted meanwhile is refused), and a real change of either is handed to RecordOrganizationIdentityChangeAction
    // (payout account back to review, event, notifications) in the same transaction. A change of contact email (any
    // admin may make it) is recorded first and announced to the previous address and every owner
    // (RecordOrganizationContactEmailChangeAction), so the identity notices also reach the old address. The logo is
    // stored only after the transaction commits -- never for a refused save, and no lock held over file storage.
    public function execute(OrganizationDTO $dto): Organization
    {
        $organization = DB::transaction(function () use ($dto) {
            $organization = Organization::query()->whereKey($dto->organization->id)->lockForUpdate()->firstOrFail();

            $identityChanged = EnsureCanChangeOrganizationIdentityAction::new()->execute($dto, $organization);
            $before = $organization->only(['legal_name', 'registration_number', 'email']);

            $this->fill($organization, $dto);
            $organization->save();

            if ($before['email'] !== $organization->email) {
                RecordOrganizationContactEmailChangeAction::new()->execute($organization, $dto->user, $before['email']);
            }

            RecordOrganizationIdentityChangeAction::new()->execute($organization, $dto->user, $identityChanged, $before);

            return $organization;
        });

        $dto->organization = $organization;
        $this->updateLogo($dto);

        return $organization->refresh();
    }

    private function fill(Organization $organization, OrganizationDTO $dto): void
    {
        foreach ([
            'name' => $dto->name,
            'legal_name' => $dto->legalName,
            'registration_number' => $dto->registrationNumber,
            'description' => $dto->description,
            'email' => $dto->email,
            'phone' => $dto->phone,
            'is_provider' => $dto->isProvider,
            'is_consumer' => $dto->isConsumer,
            'self_apply_enabled' => $dto->selfApplyEnabled,
        ] as $column => $value) {
            if (! is_null($value)) {
                $organization->{$column} = $value;
            }
        }
    }

    private function updateLogo(OrganizationDTO $dto): void
    {
        $fileService = FileService::new();

        if ($dto->logo) {
            $oldLogo = $dto->organization->logo;

            $fileData = $fileService->uploadFile(FileUploadDTO::new()->fromArray([
                'disk' => 'public',
                'path' => 'logos',
                'file' => $dto->logo,
            ]));

            $file = $fileService->saveFile($dto->user, $fileData);
            $dto->organization->logoFile()->sync([$file->id]);

            if ($oldLogo) {
                $fileService->deleteFile($oldLogo);
            }
        } elseif ($dto->deleteLogo && $dto->organization->logo) {
            $oldLogo = $dto->organization->logo;
            $dto->organization->logoFile()->sync([]);
            $fileService->deleteFile($oldLogo);
        }
    }
}
