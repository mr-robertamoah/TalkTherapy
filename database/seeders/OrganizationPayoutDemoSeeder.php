<?php

namespace Database\Seeders;

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\PayoutDestinationTypeEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\Profession;
use App\Models\Refund;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// SCRUM-545 (P8-5): organisation payouts. All adults; passwords: "password". Shown only while
// PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true. Rows are inserted directly -- no Paystack call, no earnings action.
// Every share is 20% of a GHS payment by `orgpayouts_demo_client`'s own card (fee 10%):
// - "Organisation Payouts Demo Clinic -- Ready" (verified provider): owner `orgpayouts_demo_owner`, ADMIN
//   `orgpayouts_demo_admin` (sees the section, can't withdraw). Its approved GHS payout account is past its wait.
//   Counsellor `orgpayouts_demo_counsellor`. Shares:
//   - GHS 27.00 and GHS 36.00 PENDING -- GHS 63.00 available, above the default GHS 50.00 minimum, so Withdraw works.
//     There is no Paystack key in development, so the transfer is refused and the payout FAILS: the two shares come
//     back to PENDING (the dashboard shows the failed payout and the same GHS 63.00 again).
//   - GHS 18.00 PENDING, but its payment has a refund in progress: never claimable (not in the available balance).
//   - GHS 45.00 and GHS 27.00 PAID_OUT by a SUCCEEDED payout of GHS 72.00 a week ago.
// - "Organisation Payouts Demo Clinic -- Waiting" (verified provider, same owner): its account was approved an hour ago,
//   so payouts are held until the wait has passed. Counsellor `orgpayouts_demo_counsellor2`; GHS 54.00 PENDING.
// Skipped once the owner exists.
class OrganizationPayoutDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const OWNER = 'orgpayouts_demo_owner';

    public const ADMIN = 'orgpayouts_demo_admin';

    public const CLINIC = 'Organisation Payouts Demo Clinic';

    private User $client;

    private ?User $reviewer;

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
        $this->client = $this->person('orgpayouts_demo_client', 'Client');
        $this->reviewer = User::query()->whereSuperAdmin()->orderBy('id')->first();

        // Ready: approved long enough ago that the wait (whatever it is configured to) has passed.
        $ready = $this->clinic('Ready', 'REG-ORGPAYOUTS-001', $owner);
        $ready->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
        $this->account($ready, $owner, now()->subHours(OrganizationPayoutAccount::waitHours() + 24));
        [$counsellor, $terms] = $this->counsellorWithShare($ready, $owner, 'orgpayouts_demo_counsellor', 'Counsellor');

        $this->share($ready, $counsellor, $terms, 15000);
        $this->share($ready, $counsellor, $terms, 20000);

        $refunding = $this->share($ready, $counsellor, $terms, 10000);
        Refund::query()->create([
            'transaction_id' => $refunding->transaction_id, 'requested_by_id' => $this->client->id,
            'reference' => 'orgpayouts_demo_refund_'.Str::lower(Str::random(10)), 'amount' => 10000,
            'currency' => 'GHS', 'reason' => 'Seeded (SCRUM-545).', 'status' => RefundStatusEnum::pending->value,
        ]);

        $this->paidOut($ready, $owner, [
            $this->share($ready, $counsellor, $terms, 25000, now()->subWeeks(2)),
            $this->share($ready, $counsellor, $terms, 15000, now()->subWeeks(2)),
        ]);

        // Waiting: approved an hour ago.
        $waiting = $this->clinic('Waiting', 'REG-ORGPAYOUTS-002', $owner);
        $this->account($waiting, $owner, now()->subHour());
        [$counsellor2, $terms2] = $this->counsellorWithShare($waiting, $owner, 'orgpayouts_demo_counsellor2', 'Counsellor Two');
        $this->share($waiting, $counsellor2, $terms2, 30000);
    }

    // A SUCCEEDED payout a week ago of $shares, which are PAID_OUT.
    private function paidOut(Organization $clinic, User $owner, array $shares): void
    {
        $account = $clinic->payoutAccount()->first();
        $at = now()->subWeek();

        $payout = new OrganizationPayout([
            'organization_id' => $clinic->id,
            'initiated_by_id' => $owner->id,
            'reference' => OrganizationPayout::REFERENCE_PREFIX.Str::uuid(),
            'transfer_code' => 'TRF_orgpayouts_demo_'.$clinic->id,
            'amount' => array_sum(array_map(fn (OrganizationEarning $share) => $share->amount, $shares)),
            'currency' => 'GHS',
            'status' => CounsellorPayoutStatusEnum::succeeded->value,
            'payout_account_revision' => $account->revision,
            'recipient_code' => $account->recipient_code,
        ]);
        $payout->forceFill(['send_attempted_at' => $at, 'created_at' => $at, 'updated_at' => $at])->save();

        foreach ([CounsellorPayoutStatusEnum::pending, CounsellorPayoutStatusEnum::processing, CounsellorPayoutStatusEnum::succeeded] as $status) {
            $payout->statusHistories()->create(['status' => $status->value, 'source' => CounsellorPayoutStatusSourceEnum::initiate->value]);
        }

        foreach ($shares as $share) {
            $share->update(['status' => OrganizationEarningStatusEnum::paidOut->value, 'organization_payout_id' => $payout->id]);
            $share->statusHistories()->create(['status' => OrganizationEarningStatusEnum::processing->value, 'source' => OrganizationEarningStatusSourceEnum::payout->value, 'message' => 'Claimed by a payout.', 'actor_id' => $owner->id]);
            $share->statusHistories()->create(['status' => OrganizationEarningStatusEnum::paidOut->value, 'source' => OrganizationEarningStatusSourceEnum::payout->value, 'message' => 'Paid out.']);
        }
    }

    // A successful payment of $gross for the counsellor's therapy: the counsellor's earning (PENDING) and the clinic's 20%
    // share (PENDING), as GenerateCounsellorEarningsAction writes them at a 10% fee.
    private function share(Organization $clinic, Counsellor $counsellor, OrganizationCounsellorCompensation $terms, int $gross, $at = null): OrganizationEarning
    {
        $therapy = Therapy::query()->where('counsellor_id', $counsellor->id)->first();
        $fee = intdiv($gross, 10);
        $share = intdiv(($gross - $fee) * 2000, 10000);

        $transaction = Transaction::query()->create([
            'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $this->client->id,
            'reference' => 'orgpayouts_demo_'.Str::lower(Str::random(12)), 'amount' => $gross, 'currency' => 'GHS',
            'status' => TransactionStatusEnum::success->value,
        ]);

        $earning = CounsellorEarning::query()->create([
            'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id,
            'gross_amount' => $gross, 'fee_amount' => $fee, 'organization_share_amount' => $share,
            'net_amount' => $gross - $fee - $share, 'currency' => 'GHS',
            'revenue_share_organization_id' => $clinic->id, 'status' => CounsellorEarningStatusEnum::pending->value,
        ]);

        $organizationEarning = OrganizationEarning::query()->create([
            'organization_id' => $clinic->id, 'counsellor_earning_id' => $earning->id, 'transaction_id' => $transaction->id,
            'counsellor_id' => $counsellor->id, 'organization_counsellor_compensation_id' => $terms->id,
            'base_amount' => $gross - $fee, 'share_bps' => 2000, 'amount' => $share, 'currency' => 'GHS',
            'status' => OrganizationEarningStatusEnum::pending->value,
        ]);
        $organizationEarning->statusHistories()->create([
            'status' => OrganizationEarningStatusEnum::pending->value, 'source' => OrganizationEarningStatusSourceEnum::generation->value,
        ]);

        if ($at) {
            foreach ([$transaction, $earning, $organizationEarning] as $model) {
                $model->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
            }
        }

        return $organizationEarning;
    }

    private function clinic(string $state, string $registrationNumber, User $owner): Organization
    {
        $clinic = Organization::factory()->create([
            'name' => self::CLINIC.' -- '.$state,
            'legal_name' => self::CLINIC.' '.$state.' Ltd',
            'registration_number' => $registrationNumber,
            'description' => 'Seeded provider organisation for organisation payouts (SCRUM-545).',
            'email' => 'org.payouts.demo.'.strtolower($state).'@example.com',
            'is_provider' => true,
            'is_consumer' => false,
            'self_apply_enabled' => false,
            'verified_at' => now()->subMonths(2),
        ]);
        $clinic->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

        return $clinic;
    }

    // An approved GHS bank account (approved at $approvedAt), with its created and approved events.
    private function account(Organization $clinic, User $owner, $approvedAt): void
    {
        $account = OrganizationPayoutAccount::query()->create([
            'organization_id' => $clinic->id,
            'type' => PayoutDestinationTypeEnum::nuban->value,
            'bank_code' => '030100',
            'bank_name' => 'GCB Bank',
            'account_name' => $clinic->legal_name,
            'masked_account_number' => '**** '.(5100 + $clinic->id % 100),
            'recipient_code' => 'RCP_orgpayouts_demo_'.$clinic->id,
            'currency' => 'GHS',
            'status' => OrganizationPayoutAccountStatusEnum::approved->value,
            'revision' => 1,
            'created_by_id' => $owner->id,
            'reviewed_by_id' => $this->reviewer?->id,
            'reviewed_at' => $approvedAt,
            'usable_from' => OrganizationPayoutAccount::usableFromIfApprovedAt($approvedAt),
        ]);

        OrganizationPayoutAccountEvent::record($account, OrganizationPayoutAccountEvent::CREATED, $owner, legalName: $clinic->legal_name);
        OrganizationPayoutAccountEvent::record($account, OrganizationPayoutAccountEvent::APPROVED, $this->reviewer, legalName: $clinic->legal_name);
    }

    /**
     * A verified counsellor ACTIVE at the clinic on free terms with a 20% share, and a therapy with the client.
     *
     * @return array{0: Counsellor, 1: OrganizationCounsellorCompensation}
     */
    private function counsellorWithShare(Organization $clinic, User $owner, string $username, string $last): array
    {
        $user = $this->person($username, $last);
        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. OrgPayouts '.$last,
            'about' => 'Seeded counsellor whose clinic takes a 20% revenue share (SCRUM-545).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subMonths(2), 'verification_expires_at' => now()->addMonths(10)])->save();

        $affiliation = OrganizationCounsellor::query()->create([
            'organization_id' => $clinic->id, 'counsellor_id' => $counsellor->id,
            'status' => OrganizationCounsellorStatusEnum::active->value, 'source' => 'INVITED',
        ]);
        $terms = $affiliation->compensations()->create([
            'set_by_id' => $owner->id,
            'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
            'revenue_share_bps' => 2000,
            'effective_from' => now()->subMonths(2),
        ]);

        $this->client->addedTherapies()->create([
            'name' => 'Organisation Payouts Demo Therapy', 'background_story' => 'Seeded for organisation payouts (SCRUM-545).',
            'counsellor_id' => $counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => false, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => 150, 'currency' => 'GHS', 'per' => TherapyPerPaymentEnum::therapy->value],
        ]);

        return [$counsellor, $terms];
    }

    private function person(string $username, string $last): User
    {
        return User::factory()->create([
            'firstName' => 'OrgPayouts', 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(36)->toDateString(), 'country' => 'Ghana',
        ]);
    }
}
