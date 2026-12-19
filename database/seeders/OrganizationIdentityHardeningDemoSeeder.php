<?php

namespace Database\Seeders;

use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\PayoutDestinationTypeEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Counsellor;
use App\Models\CounsellorPayoutAccount;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\Request;
use App\Models\User;
use App\Support\PayoutRecipientFingerprint;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-553: organisation identity hardening. All adults; passwords: "password". Shown only while
// PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true. Rows are inserted directly (no Paystack call). Three verified
// provider organisations, all owned by `orgidentity_demo_owner`, with `orgidentity_demo_admin` as a plain ADMIN on each:
// - "Identity Demo Organisation -- Roster": a payout account waiting for review; `orgidentity_demo_removed` (an admin) was
//   removed at seeding time, so the review shows the roster change, approval is refused, and the owner can't change the account for 72 hours.
// - "Identity Demo Organisation -- Shared": a payout account waiting for review whose Paystack account is also the payout
//   destination of counsellor `orgidentity_demo_counsellor` -- the review flags "also used by 1 counsellor".
// - "Identity Demo Organisation -- Approved": an approved account already usable for payouts. The owner changing the legal
//   name sends it back for review; the admin can't change the legal name at all.
// Skipped once the owner exists.
class OrganizationIdentityHardeningDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const OWNER = 'orgidentity_demo_owner';

    public const ADMIN = 'orgidentity_demo_admin';

    public const REMOVED = 'orgidentity_demo_removed';

    public const COUNSELLOR = 'orgidentity_demo_counsellor';

    public const ORGANISATION = 'Identity Demo Organisation';

    // The made-up account the Shared organisation and the counsellor both give (only its fingerprint is stored).
    private const SHARED_BANK_CODE = '030100';

    private const SHARED_ACCOUNT_NUMBER = '0244005531';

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
        $removed = $this->person(self::REMOVED, 'Removed');

        $roster = $this->organization('Roster', 'REG-ORGIDENTITY-001', $owner, $admin);
        $this->rosterEvent($roster, OrganizationAdminEvent::ADDED, $removed, $owner, null, OrganizationAdminRoleEnum::admin->value);
        $this->rosterEvent($roster, OrganizationAdminEvent::REMOVED, $removed, $owner, OrganizationAdminRoleEnum::admin->value, null);
        $this->account($roster, $owner, ['account_name' => $roster->legal_name, 'masked_account_number' => '**** 7710'], [OrganizationPayoutAccountEvent::CREATED]);

        $shared = $this->organization('Shared', 'REG-ORGIDENTITY-002', $owner, $admin);
        $fingerprint = PayoutRecipientFingerprint::make(self::SHARED_BANK_CODE, self::SHARED_ACCOUNT_NUMBER);
        $this->account($shared, $owner, [
            'account_name' => 'Ama Owusu',
            'masked_account_number' => '**** 5531',
            'recipient_fingerprint' => $fingerprint,
        ], [OrganizationPayoutAccountEvent::CREATED]);
        $this->counsellorWithAccount($fingerprint);

        $approved = $this->organization('Approved', 'REG-ORGIDENTITY-003', $owner, $admin);
        $approvedAt = now()->subDays(5);
        $this->account($approved, $owner, [
            'account_name' => $approved->legal_name,
            'masked_account_number' => '**** 2044',
            'status' => OrganizationPayoutAccountStatusEnum::approved->value,
            'reviewed_by_id' => User::query()->whereSuperAdmin()->orderBy('id')->value('id'),
            'reviewed_at' => $approvedAt,
            'usable_from' => OrganizationPayoutAccount::usableFromIfApprovedAt($approvedAt),
        ], [OrganizationPayoutAccountEvent::CREATED, OrganizationPayoutAccountEvent::APPROVED]);
    }

    private function organization(string $state, string $registrationNumber, User $owner, User $admin): Organization
    {
        $organization = Organization::factory()->create([
            'name' => self::ORGANISATION.' -- '.$state,
            'legal_name' => self::ORGANISATION.' '.$state.' Ltd',
            'registration_number' => $registrationNumber,
            'description' => 'Seeded provider organisation for organisation identity hardening (SCRUM-553).',
            'email' => 'identity.demo.'.strtolower($state).'@example.com',
            'is_provider' => true,
            'is_consumer' => false,
            'self_apply_enabled' => false,
            'verified_at' => now()->subMonths(2),
        ]);
        $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
        $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
        $this->rosterEvent($organization, OrganizationAdminEvent::ADDED, $owner, $owner, null, OrganizationAdminRoleEnum::owner->value);
        $this->rosterEvent($organization, OrganizationAdminEvent::ADDED, $admin, $owner, null, OrganizationAdminRoleEnum::admin->value);

        // The accepted verification request carrying the legal name the review compares with.
        $request = new Request([
            'type' => RequestTypeEnum::organization->value,
            'status' => RequestStatusEnum::accepted->value,
            'data' => ['registrationNumber' => $organization->registration_number, 'legalName' => $organization->legal_name],
        ]);
        $request->from()->associate($organization);
        $request->for()->associate($organization);
        $request->save();

        return $organization;
    }

    // Dated now: created_at is never mass-assigned (and on MySQL a trigger dates it by the database clock).
    private function rosterEvent(Organization $organization, string $action, User $subject, User $actor, ?string $from, ?string $to): void
    {
        OrganizationAdminEvent::query()->create([
            'organization_id' => $organization->id,
            'action' => $action,
            'user_id' => $subject->id,
            'actor_id' => $actor->id,
            'from_role' => $from,
            'to_role' => $to,
        ]);
    }

    /**
     * @param  array<int, string>  $events  in order
     */
    private function account(Organization $organization, User $owner, array $attributes, array $events): void
    {
        $account = OrganizationPayoutAccount::query()->create([
            'organization_id' => $organization->id,
            'type' => PayoutDestinationTypeEnum::nuban->value,
            'bank_code' => self::SHARED_BANK_CODE,
            'bank_name' => 'GCB Bank',
            'recipient_code' => 'RCP_orgidentity_demo_'.$organization->id,
            'currency' => 'GHS',
            'status' => OrganizationPayoutAccountStatusEnum::pendingReview->value,
            'revision' => 1,
            'created_by_id' => $owner->id,
            ...$attributes,
        ]);

        foreach ($events as $action) {
            OrganizationPayoutAccountEvent::record($account, $action, $action === OrganizationPayoutAccountEvent::CREATED ? $owner : null, legalName: $organization->legal_name);
        }
    }

    private function counsellorWithAccount(string $fingerprint): void
    {
        $user = $this->person(self::COUNSELLOR, 'Counsellor');
        $counsellor = Counsellor::factory()->create(['user_id' => $user->id, 'email' => $user->email]);

        CounsellorPayoutAccount::query()->create([
            'counsellor_id' => $counsellor->id,
            'type' => PayoutDestinationTypeEnum::nuban->value,
            'bank_code' => self::SHARED_BANK_CODE,
            'bank_name' => 'GCB Bank',
            'account_name' => 'Ama Owusu',
            'masked_account_number' => '**** 5531',
            'recipient_code' => 'RCP_orgidentity_demo_counsellor_'.$counsellor->id,
            'recipient_fingerprint' => $fingerprint,
            'currency' => 'GHS',
        ]);
    }

    private function person(string $username, string $last): User
    {
        return User::factory()->create([
            'firstName' => 'OrgIdentity', 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(38)->toDateString(), 'country' => 'Ghana',
        ]);
    }
}
