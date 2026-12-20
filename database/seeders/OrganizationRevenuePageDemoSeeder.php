<?php

namespace Database\Seeders;

use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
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
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// SCRUM-546 (P8-6): the organisation revenue page. All adults; passwords: "password". Shown only while
// PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true. Rows are inserted directly -- no Paystack call, no earnings action.
// "Organisation Revenue Demo Organisation" (verified provider, approved GHS payout account past its wait): owner
// `orgrevenue_demo_owner`, ADMIN `orgrevenue_demo_admin`. Every share is of a GHS payment after a 10% fee:
// - `orgrevenue_demo_counsellor` (20% share): two payments a month (GHS 200.00 and 150.00) for the last 14 months,
//   paid by `orgrevenue_demo_client` for a named therapy.
// - `orgrevenue_demo_counsellor2` (15% share): one GHS 300.00 payment a month for the last 8 months, by
//   `orgrevenue_demo_anon_client` for an ANONYMOUS therapy; plus one this month that was refunded (share REVERSED).
// Shares from two or more months ago were paid out by a SUCCEEDED payout early the next month; last month's and this
// month's are PENDING. Two FAILED payouts: one the job refused (billing suspended at the time), one Paystack refused.
// That is 23 monthly rows on the Earnings list (two pages of 20) and 14 payouts. Skipped once the owner exists.
class OrganizationRevenuePageDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const OWNER = 'orgrevenue_demo_owner';

    public const ADMIN = 'orgrevenue_demo_admin';

    public const ORGANIZATION = 'Organisation Revenue Demo Organisation';

    public const ANONYMOUS_THERAPY = 'Organisation Revenue Demo Private Therapy';

    public const REFUND_REASON = 'Seeded refund reason (SCRUM-546) -- never shown to the organisation.';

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
        $client = $this->person('orgrevenue_demo_client', 'Client');
        $anonymousClient = $this->person('orgrevenue_demo_anon_client', 'Private Client');
        $this->reviewer = User::query()->whereSuperAdmin()->orderBy('id')->first();

        $organization = Organization::factory()->create([
            'name' => self::ORGANIZATION,
            'legal_name' => self::ORGANIZATION.' Ltd',
            'registration_number' => 'REG-ORGREVENUE-001',
            'description' => 'Seeded provider organisation for the revenue page (SCRUM-546).',
            'email' => 'org.revenue.demo@example.com',
            'is_provider' => true,
            'is_consumer' => false,
            'self_apply_enabled' => false,
            'verified_at' => now()->subMonths(16),
        ]);
        $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
        $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
        $this->account($organization, $owner);

        [$first, $firstTerms] = $this->counsellorWithShare($organization, $owner, 'orgrevenue_demo_counsellor', 'Ama', 2000);
        [$second, $secondTerms] = $this->counsellorWithShare($organization, $owner, 'orgrevenue_demo_counsellor2', 'Kofi', 1500);
        $named = $this->therapy($client, $first, 'Organisation Revenue Demo Therapy', false);
        $anonymous = $this->therapy($anonymousClient, $second, self::ANONYMOUS_THERAPY, true);

        $paidByMonth = [];

        foreach (range(13, 0) as $monthsAgo) {
            $shares = [
                $this->share($organization, $first, $firstTerms, $named, $client, 20000, $this->dayIn($monthsAgo, 0)),
                $this->share($organization, $first, $firstTerms, $named, $client, 15000, $this->dayIn($monthsAgo, 1)),
            ];

            if ($monthsAgo <= 7) {
                $shares[] = $this->share($organization, $second, $secondTerms, $anonymous, $anonymousClient, 30000, $this->dayIn($monthsAgo, 2));
            }

            if ($monthsAgo >= 2) {
                $paidByMonth[$monthsAgo] = $shares;
            }
        }

        foreach ($paidByMonth as $monthsAgo => $shares) {
            $this->paidOut($organization, $owner, $shares, now()->subMonthsNoOverflow($monthsAgo - 1)->startOfMonth()->addDays(2)->setTime(9, 0));
        }

        // This month: a payment to the anonymous therapy that was refunded -- its share REVERSED.
        $refunded = $this->share($organization, $second, $secondTerms, $anonymous, $anonymousClient, 30000, $this->dayIn(0, 3));
        Refund::query()->create([
            'transaction_id' => $refunded->transaction_id, 'requested_by_id' => $anonymousClient->id,
            'reference' => 'orgrevenue_demo_refund_'.Str::lower(Str::random(10)), 'amount' => 30000,
            'currency' => 'GHS', 'reason' => self::REFUND_REASON, 'status' => RefundStatusEnum::success->value,
        ]);
        $refunded->update(['status' => OrganizationEarningStatusEnum::reversed->value]);
        $refunded->counsellorEarning->update(['status' => CounsellorEarningStatusEnum::reversed->value]);
        $refunded->statusHistories()->create([
            'status' => OrganizationEarningStatusEnum::reversed->value, 'source' => OrganizationEarningStatusSourceEnum::refundReconciliation->value,
            'message' => 'Reversed -- the payment was refunded.',
        ]);

        // Two failed payouts (their shares went back to the balance at the time).
        $this->failedPayout($organization, $owner, 10350, GetOrganizationPayoutHoldAction::failureReason(GetOrganizationPayoutHoldAction::BILLING_SUSPENDED), now()->subMonthsNoOverflow(1)->startOfMonth()->addDays(5));
        $this->failedPayout($organization, $owner, 10350, 'Seeded Paystack reason (SCRUM-546): Account details are invalid.', now()->subDays(1));
    }

    // A day in the month $monthsAgo months back -- the 10th (plus $offset days) at 10:00, or, this month, a few hours
    // before now (never before the month began, never in the future).
    private function dayIn(int $monthsAgo, int $offset): CarbonInterface
    {
        if ($monthsAgo === 0) {
            return now()->startOfMonth()->max(now()->subHours(3 + $offset));
        }

        return now()->subMonthsNoOverflow($monthsAgo)->startOfMonth()->addDays(9 + $offset)->setTime(10, 0);
    }

    // A SUCCEEDED payout at $at of $shares, which are PAID_OUT.
    private function paidOut(Organization $organization, User $owner, array $shares, CarbonInterface $at): void
    {
        $payout = $this->payout($organization, $owner, array_sum(array_map(fn (OrganizationEarning $share) => $share->amount, $shares)), CounsellorPayoutStatusEnum::succeeded, null, $at);

        foreach ($shares as $share) {
            $share->update(['status' => OrganizationEarningStatusEnum::paidOut->value, 'organization_payout_id' => $payout->id]);
            $share->statusHistories()->create(['status' => OrganizationEarningStatusEnum::paidOut->value, 'source' => OrganizationEarningStatusSourceEnum::payout->value, 'message' => 'Paid out.']);
        }
    }

    private function failedPayout(Organization $organization, User $owner, int $amount, string $reason, CarbonInterface $at): void
    {
        $this->payout($organization, $owner, $amount, CounsellorPayoutStatusEnum::failed, $reason, $at);
    }

    private function payout(Organization $organization, User $owner, int $amount, CounsellorPayoutStatusEnum $status, ?string $reason, CarbonInterface $at): OrganizationPayout
    {
        $account = $organization->payoutAccount()->first();

        $payout = new OrganizationPayout([
            'organization_id' => $organization->id,
            'initiated_by_id' => $owner->id,
            'reference' => OrganizationPayout::REFERENCE_PREFIX.Str::uuid(),
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => $status->value,
            'payout_account_revision' => $account->revision,
            'recipient_code' => $account->recipient_code,
            'failure_reason' => $reason,
        ]);
        $payout->forceFill(['send_attempted_at' => $at, 'created_at' => $at, 'updated_at' => $at->copy()->addMinutes(5)])->save();
        $payout->statusHistories()->create(['status' => $status->value, 'source' => CounsellorPayoutStatusSourceEnum::initiate->value, 'message' => $reason]);

        return $payout;
    }

    // A successful payment of $gross for the therapy at $at: the counsellor's earning and the organisation's share (both
    // PENDING), as GenerateCounsellorEarningsAction writes them at a 10% fee.
    private function share(Organization $organization, Counsellor $counsellor, OrganizationCounsellorCompensation $terms, Therapy $therapy, User $client, int $gross, CarbonInterface $at): OrganizationEarning
    {
        $fee = intdiv($gross, 10);
        $share = intdiv(($gross - $fee) * $terms->revenue_share_bps, 10000);

        $transaction = Transaction::query()->create([
            'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id,
            'reference' => 'orgrevenue_demo_'.Str::lower(Str::random(12)), 'amount' => $gross, 'currency' => 'GHS',
            'status' => TransactionStatusEnum::success->value,
        ]);

        $earning = CounsellorEarning::query()->create([
            'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id,
            'gross_amount' => $gross, 'fee_amount' => $fee, 'organization_share_amount' => $share,
            'net_amount' => $gross - $fee - $share, 'currency' => 'GHS',
            'revenue_share_organization_id' => $organization->id, 'status' => CounsellorEarningStatusEnum::pending->value,
        ]);

        $organizationEarning = OrganizationEarning::query()->create([
            'organization_id' => $organization->id, 'counsellor_earning_id' => $earning->id, 'transaction_id' => $transaction->id,
            'counsellor_id' => $counsellor->id, 'organization_counsellor_compensation_id' => $terms->id,
            'base_amount' => $gross - $fee, 'share_bps' => $terms->revenue_share_bps, 'amount' => $share, 'currency' => 'GHS',
            'status' => OrganizationEarningStatusEnum::pending->value,
        ]);
        $organizationEarning->statusHistories()->create([
            'status' => OrganizationEarningStatusEnum::pending->value, 'source' => OrganizationEarningStatusSourceEnum::generation->value,
        ]);

        foreach ([$transaction, $earning, $organizationEarning] as $model) {
            $model->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }

        return $organizationEarning;
    }

    // An approved GHS bank account, past its wait, with its created and approved events.
    private function account(Organization $organization, User $owner): void
    {
        $approvedAt = now()->subHours(OrganizationPayoutAccount::waitHours() + 24 * 30 * 15);

        $account = OrganizationPayoutAccount::query()->create([
            'organization_id' => $organization->id,
            'type' => PayoutDestinationTypeEnum::nuban->value,
            'bank_code' => '030100',
            'bank_name' => 'GCB Bank',
            'account_name' => $organization->legal_name,
            'masked_account_number' => '**** 6120',
            'recipient_code' => 'RCP_orgrevenue_demo_'.$organization->id,
            'currency' => 'GHS',
            'status' => OrganizationPayoutAccountStatusEnum::approved->value,
            'revision' => 1,
            'created_by_id' => $owner->id,
            'reviewed_by_id' => $this->reviewer?->id,
            'reviewed_at' => $approvedAt,
            'usable_from' => OrganizationPayoutAccount::usableFromIfApprovedAt($approvedAt),
        ]);

        OrganizationPayoutAccountEvent::record($account, OrganizationPayoutAccountEvent::CREATED, $owner, legalName: $organization->legal_name);
        OrganizationPayoutAccountEvent::record($account, OrganizationPayoutAccountEvent::APPROVED, $this->reviewer, legalName: $organization->legal_name);
    }

    /**
     * A verified counsellor ACTIVE at the organisation on free terms with a $bps share.
     *
     * @return array{0: Counsellor, 1: OrganizationCounsellorCompensation}
     */
    private function counsellorWithShare(Organization $organization, User $owner, string $username, string $first, int $bps): array
    {
        $user = $this->person($username, 'Counsellor '.$first);
        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. OrgRevenue '.$first,
            'about' => 'Seeded counsellor whose organisation takes a revenue share (SCRUM-546).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subMonths(16), 'verification_expires_at' => now()->addMonths(10)])->save();

        $affiliation = OrganizationCounsellor::query()->create([
            'organization_id' => $organization->id, 'counsellor_id' => $counsellor->id,
            'status' => OrganizationCounsellorStatusEnum::active->value, 'source' => 'INVITED',
        ]);
        $terms = $affiliation->compensations()->create([
            'set_by_id' => $owner->id,
            'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
            'revenue_share_bps' => $bps,
            'effective_from' => now()->subMonths(15),
        ]);

        return [$counsellor, $terms];
    }

    private function therapy(User $client, Counsellor $counsellor, string $name, bool $anonymous): Therapy
    {
        return $client->addedTherapies()->create([
            'name' => $name, 'background_story' => 'Seeded for the organisation revenue page (SCRUM-546).',
            'counsellor_id' => $counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => $anonymous, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => 200, 'currency' => 'GHS', 'per' => TherapyPerPaymentEnum::therapy->value],
        ]);
    }

    private function person(string $username, string $last): User
    {
        return User::factory()->create([
            'firstName' => 'OrgRevenue', 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(36)->toDateString(), 'country' => 'Ghana',
        ]);
    }
}
