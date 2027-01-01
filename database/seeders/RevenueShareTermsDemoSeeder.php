<?php

namespace Database\Seeders;

use App\Actions\Request\CreateRequestAction;
use App\DTOs\CreateRequestDTO;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\Profession;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-541 (P8-1): revenue-share terms -- a verified provider organisation's share of a counsellor's personal
// earnings, agreed in the compensation negotiation. All adults; passwords: "password".
// - "Revenue Share Demo Clinic" (verified, provider): owner `revshare_demo_owner`.
//   - `revshare_demo_agreed_counsellor` (Dr. RevShare Agreed): ACTIVE, latest agreed terms free with a 15% share --
//     shown on their My Organizations page.
//   - `revshare_demo_pending_counsellor` (Dr. RevShare Pending): affiliated, PENDING, with the clinic's proposal still
//     waiting on them -- GHS 5,000 fixed plus a 12.5% share -- to accept or counter.
//   - `revshare_demo_new_counsellor` (Dr. RevShare New): affiliated, PENDING, no terms and no negotiation -- "set terms"
//     with a share, from the clinic's dashboard.
// - "Revenue Share Demo Second Clinic" (verified, provider): owner `revshare_demo_other_owner`. Dr. RevShare Agreed is
//   ACTIVE here too, on free terms with no share -- proposing a share is refused (they share with the first clinic).
// - "Revenue Share Demo Unverified Clinic" (provider, NOT verified): owner `revshare_demo_unverified_owner` -- its terms
//   form has no share field.
// Accounts and rows are found first and made only if missing, so it runs again (or alone) without duplicates.
class RevenueShareTermsDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const CLINIC = 'Revenue Share Demo Clinic';

    public const SECOND_CLINIC = 'Revenue Share Demo Second Clinic';

    public const UNVERIFIED_CLINIC = 'Revenue Share Demo Unverified Clinic';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        DB::transaction(function () {
            $owner = $this->person('revshare_demo_owner', 'RevShare', 'Owner');
            $clinic = $this->organization(self::CLINIC, 'REG-REVSHARE-001', $owner, verified: true);

            $agreed = $this->counsellor('revshare_demo_agreed_counsellor', 'Agreed');
            $agreedAffiliation = $this->affiliate($clinic, $agreed, OrganizationCounsellorStatusEnum::active);
            if (! $agreedAffiliation->compensations()->exists()) {
                $agreedAffiliation->compensations()->create([
                    'set_by_id' => $owner->id,
                    'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
                    'revenue_share_bps' => 1500,
                    'effective_from' => now()->subMonth(),
                ]);
            }

            $pendingAffiliation = $this->affiliate($clinic, $this->counsellor('revshare_demo_pending_counsellor', 'Pending'), OrganizationCounsellorStatusEnum::pending);
            if (! $pendingAffiliation->pendingCompensationRequest()->exists()) {
                // Straight to the request, not the propose action: no notification for seeded data.
                CreateRequestAction::new()->execute(CreateRequestDTO::new()->fromArray([
                    'for' => $pendingAffiliation,
                    'from' => $clinic,
                    'to' => $pendingAffiliation->counsellor,
                    'type' => RequestTypeEnum::organizationCounsellorCompensationChange->value,
                    'data' => [
                        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
                        'amount' => 500000, // SCRUM-607: minor units -- GHS 5,000.00
                        'currency' => 'GHS',
                        'percentage' => null,
                        'basis' => null,
                        'negotiatedRateAmount' => null,
                        'revenueShareBps' => 1250,
                        'proposedById' => $owner->id,
                    ],
                    'expiresAt' => now()->addDays(14),
                    'round' => 1,
                ]));
            }

            $this->affiliate($clinic, $this->counsellor('revshare_demo_new_counsellor', 'New'), OrganizationCounsellorStatusEnum::pending);

            $otherOwner = $this->person('revshare_demo_other_owner', 'RevShare', 'OtherOwner');
            $secondClinic = $this->organization(self::SECOND_CLINIC, 'REG-REVSHARE-002', $otherOwner, verified: true);
            $secondAffiliation = $this->affiliate($secondClinic, $agreed, OrganizationCounsellorStatusEnum::active);
            if (! $secondAffiliation->compensations()->exists()) {
                $secondAffiliation->compensations()->create([
                    'set_by_id' => $otherOwner->id,
                    'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
                    'effective_from' => now()->subWeeks(2),
                ]);
            }

            $this->organization(self::UNVERIFIED_CLINIC, 'REG-REVSHARE-003', $this->person('revshare_demo_unverified_owner', 'RevShare', 'UnverifiedOwner'), verified: false);
        });
    }

    private function organization(string $name, string $registrationNumber, User $owner, bool $verified): Organization
    {
        $organization = Organization::query()->where('name', $name)->first() ?? Organization::factory()->create([
            'name' => $name,
            'legal_name' => "{$name} Ltd",
            'registration_number' => $registrationNumber,
            'description' => 'Seeded provider organisation for revenue-share terms (SCRUM-541).',
            'email' => str_replace(' ', '.', strtolower($name)).'@example.com',
            'is_provider' => true,
            'is_consumer' => false,
            'self_apply_enabled' => false,
            'verified_at' => $verified ? now() : null,
        ]);

        if (! $organization->admins()->whereKey($owner->id)->exists()) {
            $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
        }

        return $organization;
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

    private function counsellor(string $username, string $last): Counsellor
    {
        $user = $this->person($username, 'RevShare', $last);

        if ($user->counsellor) {
            return $user->counsellor;
        }

        $counsellor = $user->counsellor()->create([
            'name' => "Dr. RevShare {$last}",
            'about' => 'Seeded counsellor for revenue-share terms (SCRUM-541).',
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
}
