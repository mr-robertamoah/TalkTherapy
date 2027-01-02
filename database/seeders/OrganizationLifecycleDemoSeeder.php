<?php

namespace Database\Seeders;

use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationMember;
use App\Models\Profession;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-519: an organisation to try creating one, proposing a counsellor's terms and ending a membership or an
// affiliation -- on its own, so ending things here never disturbs the other organisation demos. All adults; passwords:
// "password".
// - "Lifecycle Demo Collective" (verified, provider and consumer): owner `org_lifecycle_owner`, plain admin
//   `org_lifecycle_admin`.
//   - `org_lifecycle_terms_counsellor` (Dr. Lifecycle TermsCounsellor): affiliated, PENDING, no terms and no
//     negotiation -- "set terms" on their row.
//   - `org_lifecycle_active_counsellor` (Dr. Lifecycle ActiveCounsellor): ACTIVE, on free terms -- "end" on their row.
//   - `org_lifecycle_member`: an ACTIVE member on a retainer -- "end" on their row.
//   - `org_lifecycle_former_member`: a membership already ENDED (by the owner, "Moved to another employer.").
// - `org_lifecycle_outsider`: in no organisation -- creates one from My Organizations; and is refused if they try to
//   end anything above.
// Accounts and rows are found first and made only if missing, so it runs again (or alone) without duplicates.
class OrganizationLifecycleDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const ORGANIZATION = 'Lifecycle Demo Collective';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        DB::transaction(function () {
            $owner = $this->person('org_lifecycle_owner', 'Lifecycle', 'Owner');
            $admin = $this->person('org_lifecycle_admin', 'Lifecycle', 'Admin');
            $this->person('org_lifecycle_outsider', 'Lifecycle', 'Outsider');

            $organization = Organization::query()->where('name', self::ORGANIZATION)->first() ?? Organization::factory()->create([
                'name' => self::ORGANIZATION,
                'legal_name' => 'Lifecycle Demo Collective Ltd',
                'registration_number' => 'REG-LIFECYCLE-001',
                'description' => 'Seeded organisation for proposing terms and ending memberships and affiliations (SCRUM-519).',
                'email' => 'contact@lifecycle.example.com',
                'is_provider' => true,
                'is_consumer' => true,
                'self_apply_enabled' => false,
                'verified_at' => now(),
            ]);

            foreach ([[$owner, OrganizationAdminRoleEnum::owner], [$admin, OrganizationAdminRoleEnum::admin]] as [$user, $role]) {
                if (! $organization->admins()->whereKey($user->id)->exists()) {
                    $organization->admins()->attach($user->id, ['role' => $role->value]);
                }
            }

            $this->affiliate($organization, $this->counsellor('org_lifecycle_terms_counsellor', 'TermsCounsellor'), OrganizationCounsellorStatusEnum::pending);
            $active = $this->affiliate($organization, $this->counsellor('org_lifecycle_active_counsellor', 'ActiveCounsellor'), OrganizationCounsellorStatusEnum::active);
            if (! $active->compensations()->exists()) {
                $active->compensations()->create([
                    'set_by_id' => $owner->id,
                    'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
                    'effective_from' => now()->subMonth(),
                ]);
            }

            $member = $this->membership($organization, $this->person('org_lifecycle_member', 'Lifecycle', 'Member'));
            if (! $member->billingConfigs()->exists()) {
                $member->billingConfigs()->create([
                    'mode' => OrganizationMemberBillingModeEnum::retainer->value,
                    // SCRUM-616: a retainer covers one-to-one therapy only.
                    'include_group_therapies' => false,
                    'effective_from' => now()->subMonth(),
                ]);
            }

            $former = $this->membership($organization, $this->person('org_lifecycle_former_member', 'Lifecycle', 'FormerMember'));
            if (! $former->isEnded()) {
                $former->end($owner, 'Moved to another employer.');
            }
        });
    }

    private function person(string $username, string $first, string $last): User
    {
        return User::query()->where('username', $username)->first() ?? User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(34)->toDateString(), 'country' => 'Ghana',
        ]);
    }

    private function counsellor(string $username, string $last): Counsellor
    {
        $user = $this->person($username, 'Lifecycle', $last);

        if ($user->counsellor) {
            return $user->counsellor;
        }

        $counsellor = $user->counsellor()->create([
            'name' => "Dr. Lifecycle {$last}",
            'about' => 'Seeded counsellor affiliated with the Lifecycle Demo Collective (SCRUM-519).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        // Verified and not ended (SCRUM-31: a verified counsellor needs an end date too).
        $counsellor->forceFill(['verified_at' => now()->subMonths(2), 'verification_expires_at' => now()->addMonths(10)])->save();

        return $counsellor;
    }

    private function affiliate(Organization $organization, Counsellor $counsellor, OrganizationCounsellorStatusEnum $status): OrganizationCounsellor
    {
        return OrganizationCounsellor::query()->firstOrCreate(
            ['organization_id' => $organization->id, 'counsellor_id' => $counsellor->id],
            ['status' => $status->value, 'source' => 'INVITED'],
        );
    }

    private function membership(Organization $organization, User $user): OrganizationMember
    {
        return OrganizationMember::query()->firstOrCreate(
            ['organization_id' => $organization->id, 'user_id' => $user->id],
            ['status' => OrganizationMemberStatusEnum::active->value, 'source' => 'INVITED'],
        );
    }
}
