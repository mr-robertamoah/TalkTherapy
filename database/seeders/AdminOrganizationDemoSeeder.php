<?php

namespace Database\Seeders;

use App\Enums\AdministratorTypeEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Organization;
use App\Models\Request;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-526: the admin organisation page and rejection reasons -- passwords: "password". (The admin area demo's
// "Verify Demo Organisation", owner admin_area_org_owner, waits to be verified too: approve that one.)
// - "Reject Demo Organisation" (unverified, provider): a PENDING verification request -- reject it with a reason, then
//   sign in as its owner `org_review_owner` (or admin `org_review_admin`) to see the reason in the notification bell,
//   their requests and the email in Mailpit.
// - "Rejected Demo Organisation" (unverified, consumer): its request already REJECTED by the super admin with a reason;
//   owner `org_review_rejected_owner`.
// Found first and made only if missing, so it runs again (or alone) without duplicates.
class AdminOrganizationDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const PENDING = 'Reject Demo Organisation';

    public const REJECTED = 'Rejected Demo Organisation';

    public const REJECTION_REASON = 'The registration number REG-REJECTED-526 is not in the companies registry. Please check it and contact us.';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        $superAdmin = User::query()->whereHas('administrator', fn ($query) => $query->where('type', AdministratorTypeEnum::super->value))->orderBy('id')->first();

        DB::transaction(function () use ($superAdmin) {
            $pending = $this->organization(self::PENDING, 'Reject Demo Organisation Ltd', 'REG-REJECT-526', provider: true);
            $this->admin($pending, $this->person('org_review_owner', 'Review', 'Owner'), OrganizationAdminRoleEnum::owner);
            $this->admin($pending, $this->person('org_review_admin', 'Review', 'Admin'), OrganizationAdminRoleEnum::admin);
            $this->verificationRequest($pending, $superAdmin, RequestStatusEnum::pending);

            $rejected = $this->organization(self::REJECTED, 'Rejected Demo Organisation Ltd', 'REG-REJECTED-526', provider: false);
            $this->admin($rejected, $this->person('org_review_rejected_owner', 'Rejected', 'Owner'), OrganizationAdminRoleEnum::owner);
            $this->verificationRequest($rejected, $superAdmin, RequestStatusEnum::rejected);
        });
    }

    private function organization(string $name, string $legalName, string $registrationNumber, bool $provider): Organization
    {
        return Organization::query()->where('name', $name)->first() ?? Organization::factory()->create([
            'name' => $name,
            'legal_name' => $legalName,
            'registration_number' => $registrationNumber,
            'description' => 'Seeded organisation for the admin organisation page and verification rejection reasons (SCRUM-526).',
            'email' => str_replace(' ', '.', strtolower($name)).'@example.com',
            'is_provider' => $provider,
            'is_consumer' => ! $provider,
            'verified_at' => null,
        ]);
    }

    private function admin(Organization $organization, User $user, OrganizationAdminRoleEnum $role): void
    {
        if (! $organization->admins()->whereKey($user->id)->exists()) {
            $organization->admins()->attach($user->id, ['role' => $role->value]);
        }
    }

    private function verificationRequest(Organization $organization, ?User $superAdmin, RequestStatusEnum $status): void
    {
        if ($organization->sentRequests()->where('type', RequestTypeEnum::organization->value)->exists()) {
            return;
        }

        $data = ['registrationNumber' => $organization->registration_number, 'legalName' => $organization->legal_name];
        $request = new Request([
            'type' => RequestTypeEnum::organization->value,
            'status' => $status->value,
            'data' => $status === RequestStatusEnum::rejected ? [...$data, 'rejectionReason' => self::REJECTION_REASON] : $data,
        ]);
        $request->from()->associate($organization);
        $request->for()->associate($organization);
        if ($superAdmin) {
            $request->to()->associate($superAdmin);
        }
        if ($status === RequestStatusEnum::rejected && $superAdmin) {
            $request->responded_by_id = $superAdmin->id;
        }
        $request->save();
    }

    private function person(string $username, string $first, string $last): User
    {
        return User::query()->where('username', $username)->first() ?? User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(36)->toDateString(), 'country' => 'Ghana',
        ]);
    }
}
