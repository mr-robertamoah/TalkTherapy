<?php

namespace Database\Seeders;

use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\PayoutDestinationTypeEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\Request;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-544 (P8-4): organisation payout accounts in each state. All adults; passwords: "password". Shown only while
// PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true. Account rows are inserted directly (no Paystack call). Four
// verified provider clinics, all owned by `orgpayout_demo_owner`:
// - "Payout Account Demo Clinic -- New": no payout account yet (add one).
// - "Payout Account Demo Clinic -- Pending": a bank account waiting for review; `orgpayout_demo_admin` is an ADMIN
//   (not an owner) here -- sees it, can't change it, doesn't see the tax number.
// - "Payout Account Demo Clinic -- Approved": approved an hour ago, so still inside the wait before payouts may use it.
// - "Payout Account Demo Clinic -- Rejected": rejected, the account name didn't match the legal name.
// Each clinic has an accepted verification request carrying its legal name (what the review compares with). The reviews
// are by the seeded super administrator (or nobody, if there isn't one). Skipped once the owner exists.
class OrganizationPayoutAccountDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const OWNER = 'orgpayout_demo_owner';

    public const ADMIN = 'orgpayout_demo_admin';

    public const CLINIC = 'Payout Account Demo Clinic';

    private ?User $reviewer = null;

    public function run(): void
    {
        if ($this->refusedHere() || User::query()->where('username', self::OWNER)->exists()) {
            return;
        }

        DB::transaction(fn () => $this->seed());
    }

    private function seed(): void
    {
        $owner = $this->person(self::OWNER, 'Owner');
        $admin = $this->person(self::ADMIN, 'Admin');
        $reviewer = User::query()->whereSuperAdmin()->orderBy('id')->first();

        $this->reviewer = $reviewer;
        $this->clinic('New', 'REG-ORGPAYOUT-001', $owner);

        $pending = $this->clinic('Pending', 'REG-ORGPAYOUT-002', $owner);
        $pending->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
        $this->account($pending, $owner, [
            'account_name' => $pending->legal_name,
            'masked_account_number' => '**** 4821',
            'tax_identification_number' => 'C0012345678',
        ], [OrganizationPayoutAccountEvent::CREATED => [$owner, null]]);

        $approved = $this->clinic('Approved', 'REG-ORGPAYOUT-003', $owner);
        $approvedAt = now()->subHour();
        $this->account($approved, $owner, [
            'type' => PayoutDestinationTypeEnum::mobileMoney->value,
            'bank_code' => 'MTN',
            'bank_name' => 'MTN Mobile Money',
            'account_name' => $approved->legal_name,
            'masked_account_number' => '**** 3907',
            'status' => OrganizationPayoutAccountStatusEnum::approved->value,
            'reviewed_by_id' => $reviewer?->id,
            'reviewed_at' => $approvedAt,
            'usable_from' => OrganizationPayoutAccount::usableFromIfApprovedAt($approvedAt),
        ], [OrganizationPayoutAccountEvent::CREATED => [$owner, null], OrganizationPayoutAccountEvent::APPROVED => [$reviewer, null]]);

        $rejected = $this->clinic('Rejected', 'REG-ORGPAYOUT-004', $owner);
        $reason = "The account name doesn't match the organisation's legal name. Please use the clinic's own business account.";
        $this->account($rejected, $owner, [
            'account_name' => 'Kwame Mensah',
            'masked_account_number' => '**** 1150',
            'status' => OrganizationPayoutAccountStatusEnum::rejected->value,
            'reviewed_by_id' => $reviewer?->id,
            'reviewed_at' => now()->subDay(),
            'rejection_reason' => $reason,
        ], [OrganizationPayoutAccountEvent::CREATED => [$owner, null], OrganizationPayoutAccountEvent::REJECTED => [$reviewer, $reason]]);
    }

    private function clinic(string $state, string $registrationNumber, User $owner): Organization
    {
        $name = self::CLINIC.' -- '.$state;
        $clinic = Organization::factory()->create([
            'name' => $name,
            'legal_name' => self::CLINIC.' '.$state.' Ltd',
            'registration_number' => $registrationNumber,
            'description' => 'Seeded provider organisation for organisation payout accounts (SCRUM-544).',
            'email' => 'payout.account.demo.'.strtolower($state).'@example.com',
            'is_provider' => true,
            'is_consumer' => false,
            'self_apply_enabled' => false,
            'verified_at' => now()->subMonths(2),
        ]);
        $clinic->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

        // The accepted verification request, as CreateOrganizationVerificationRequestAction stores it -- its legalName is
        // what the admin review compares Paystack's account name with.
        $request = new Request([
            'type' => RequestTypeEnum::organization->value,
            'status' => RequestStatusEnum::accepted->value,
            'data' => ['registrationNumber' => $clinic->registration_number, 'legalName' => $clinic->legal_name],
        ]);
        $request->from()->associate($clinic);
        $request->for()->associate($clinic);
        if ($this->reviewer) {
            $request->to()->associate($this->reviewer);
        }
        $request->save();

        return $clinic;
    }

    /**
     * @param  array<string, array{0: ?User, 1: ?string}>  $events  action => [actor, reason], in order
     */
    private function account(Organization $clinic, User $owner, array $attributes, array $events): void
    {
        $account = OrganizationPayoutAccount::query()->create([
            'organization_id' => $clinic->id,
            'type' => PayoutDestinationTypeEnum::nuban->value,
            'bank_code' => '030100',
            'bank_name' => 'GCB Bank',
            'recipient_code' => 'RCP_orgpayout_demo_'.$clinic->id,
            'currency' => 'GHS',
            'status' => OrganizationPayoutAccountStatusEnum::pendingReview->value,
            'revision' => 1,
            'created_by_id' => $owner->id,
            ...$attributes,
        ]);

        foreach ($events as $action => [$actor, $reason]) {
            OrganizationPayoutAccountEvent::record($account, $action, $actor, $reason, $clinic->legal_name);
        }
    }

    private function person(string $username, string $last): User
    {
        return User::factory()->create([
            'firstName' => 'OrgPayout', 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(38)->toDateString(), 'country' => 'Ghana',
        ]);
    }
}
