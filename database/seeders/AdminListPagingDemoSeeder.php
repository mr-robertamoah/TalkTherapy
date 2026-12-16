<?php

namespace Database\Seeders;

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\PlatformFeeWaiver;
use App\Models\Profession;
use App\Models\Refund;
use App\Models\Request;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// SCRUM-554: more than 20 rows in every list on Admin -> Payouts and Admin -> Refund requests, so their paging and
// filters can be tried. All adults; passwords: "password". Rows are inserted directly -- no Paystack call. Each list:
// - Payout history: 24 payouts of `listpaging_demo_counsellor` ("Dr. ListPaging Counsellor") over the last 48 days --
//   18 SUCCEEDED, 3 FAILED, 3 PROCESSING.
// - Commission-free periods: 22 platform-wide week-long periods in 2020 (all over, two of them ended early).
// Shown while PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true:
// - "List Paging Demo Clinic 01" .. "21" (verified providers, owner `listpaging_demo_owner`): each has a GHS 18.00 share
//   waiting (Organisations to pay out) and a payout account waiting for review (Organisation payout accounts).
// - Organisation payout history: 22 payouts of "List Paging Demo Clinic 01" over the last 44 days, mixed statuses.
// Refund requests (all from `listpaging_demo_client`, "ListPaging Client"):
// - 22 waiting for a decision, asked over the last 22 days; 22 failed refunds, failed over the last 44 days.
// Skipped once the owner exists.
class AdminListPagingDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const OWNER = 'listpaging_demo_owner';

    public const CLIENT = 'listpaging_demo_client';

    public const COUNSELLOR = 'listpaging_demo_counsellor';

    public const CLINIC = 'List Paging Demo Clinic';

    private const ROWS = 22;

    private User $client;

    private Counsellor $counsellor;

    private Therapy $therapy;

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
        $this->client = $this->person(self::CLIENT, 'Client');
        $this->counsellor = $this->counsellor();
        $this->therapy = $this->client->addedTherapies()->create([
            'name' => 'List Paging Demo Therapy', 'background_story' => 'Seeded for admin list paging (SCRUM-554).',
            'counsellor_id' => $this->counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => false, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => 100, 'currency' => 'GHS', 'per' => TherapyPerPaymentEnum::therapy->value],
        ]);

        // The periods' creator: the first super administrator, as on the other demo seeders (the owner without one).
        $this->counsellorPayouts($this->counsellor->user);
        $this->feeWaivers(User::query()->whereSuperAdmin()->orderBy('id')->first() ?? $owner);
        $clinics = $this->clinics($owner);
        $this->organizationPayouts($clinics[0], $owner);
        $this->refunds();
    }

    private function counsellorPayouts(User $initiator): void
    {
        foreach (range(1, 24) as $i) {
            $status = match (true) {
                $i % 8 === 0 => CounsellorPayoutStatusEnum::failed,
                $i % 8 === 4 => CounsellorPayoutStatusEnum::processing,
                default => CounsellorPayoutStatusEnum::succeeded,
            };
            $at = now()->subDays($i * 2);
            $payout = new CounsellorPayout([
                'counsellor_id' => $this->counsellor->id, 'initiated_by_id' => $initiator->id,
                'reference' => 'payout_listpaging_demo_'.Str::lower(Str::random(10)), 'amount' => 5000 + $i * 100,
                'currency' => 'GHS', 'status' => $status->value,
            ]);
            $payout->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
            $payout->statusHistories()->create([
                'status' => $status->value, 'source' => CounsellorPayoutStatusSourceEnum::initiate->value,
                'message' => $status === CounsellorPayoutStatusEnum::failed ? 'Seeded failure (SCRUM-554).' : null,
            ]);
        }
    }

    private function feeWaivers(User $admin): void
    {
        $start = CarbonImmutable::parse('2020-01-06 00:00:00', 'UTC');

        foreach (range(0, self::ROWS - 1) as $week) {
            $waiver = new PlatformFeeWaiver([
                'starts_at' => $start->addWeeks($week), 'ends_at' => $start->addWeeks($week)->addDays(3),
                'reason' => 'Seeded past period (SCRUM-554).',
            ]);
            // Two of them "ended early" (cancelled).
            $waiver->forceFill(['created_by_id' => $admin->id, 'ended_by_id' => $week % 10 === 5 ? $admin->id : null])->save();
        }
    }

    /** @return array<int, Organization> */
    private function clinics(User $owner): array
    {
        return array_map(function (int $i) use ($owner) {
            $number = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $clinic = Organization::factory()->create([
                'name' => self::CLINIC.' '.$number, 'legal_name' => self::CLINIC.' '.$number.' Ltd',
                'registration_number' => 'REG-LISTPAGING-'.$number, 'email' => 'list.paging.demo.'.$number.'@example.com',
                'description' => 'Seeded provider organisation for admin list paging (SCRUM-554).',
                'is_provider' => true, 'is_consumer' => false, 'self_apply_enabled' => false, 'verified_at' => now()->subMonths(2),
            ]);
            $clinic->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

            OrganizationPayoutAccount::factory()->create([
                'organization_id' => $clinic->id, 'account_name' => $clinic->legal_name, 'created_by_id' => $owner->id,
                'recipient_code' => 'RCP_listpaging_demo_'.$clinic->id,
            ]);

            $transaction = $this->payment(10000, TransactionStatusEnum::success);
            $earning = CounsellorEarning::query()->create([
                'transaction_id' => $transaction->id, 'counsellor_id' => $this->counsellor->id,
                'gross_amount' => 10000, 'fee_amount' => 1000, 'organization_share_amount' => 1800, 'net_amount' => 7200,
                'currency' => 'GHS', 'revenue_share_organization_id' => $clinic->id, 'status' => CounsellorEarningStatusEnum::pending->value,
            ]);
            OrganizationEarning::factory()->create([
                'organization_id' => $clinic->id, 'counsellor_earning_id' => $earning->id, 'base_amount' => 9000,
                'amount' => 1800, 'currency' => 'GHS', 'status' => OrganizationEarningStatusEnum::pending->value,
            ]);

            return $clinic;
        }, range(1, 21));
    }

    private function organizationPayouts(Organization $clinic, User $owner): void
    {
        $statuses = [CounsellorPayoutStatusEnum::succeeded, CounsellorPayoutStatusEnum::succeeded, CounsellorPayoutStatusEnum::failed, CounsellorPayoutStatusEnum::processing];

        foreach (range(1, self::ROWS) as $i) {
            $status = $statuses[$i % count($statuses)];
            $at = now()->subDays($i * 2);
            $payout = new OrganizationPayout([
                'organization_id' => $clinic->id, 'initiated_by_id' => $owner->id,
                'reference' => OrganizationPayout::REFERENCE_PREFIX.Str::uuid(), 'amount' => 3000 + $i * 100, 'currency' => 'GHS',
                'status' => $status->value, 'payout_account_revision' => 1, 'recipient_code' => 'RCP_listpaging_demo_'.$clinic->id,
                'failure_reason' => $status === CounsellorPayoutStatusEnum::failed ? 'Seeded failure (SCRUM-554).' : null,
            ]);
            $payout->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }
    }

    private function refunds(): void
    {
        foreach (range(1, self::ROWS) as $i) {
            $request = new Request(['type' => RequestTypeEnum::refund->value, 'status' => 'PENDING', 'data' => ['reason' => "Seeded refund request {$i} (SCRUM-554)."]]);
            $request->from()->associate($this->client);
            $request->for()->associate($this->payment(4000 + $i * 100, TransactionStatusEnum::success));
            $request->forceFill(['created_at' => now()->subDays($i), 'updated_at' => now()->subDays($i)])->save();

            $transaction = $this->payment(2000 + $i * 100, TransactionStatusEnum::success);
            $refund = Refund::query()->create([
                'transaction_id' => $transaction->id, 'requested_by_id' => $this->client->id,
                'reference' => 'listpaging_demo_refund_'.Str::lower(Str::random(10)), 'amount' => $transaction->amount,
                'currency' => 'GHS', 'reason' => 'Seeded (SCRUM-554).', 'status' => RefundStatusEnum::failed->value,
            ]);
            $failure = $refund->statusHistories()->create([
                'status' => RefundStatusEnum::failed->value, 'source' => RefundStatusSourceEnum::webhook->value,
                'message' => 'Seeded failure (SCRUM-554).',
            ]);
            $failure->forceFill(['created_at' => now()->subDays($i * 2), 'updated_at' => now()->subDays($i * 2)])->save();
        }
    }

    private function payment(int $amount, TransactionStatusEnum $status): Transaction
    {
        return Transaction::query()->create([
            'for_type' => Therapy::class, 'for_id' => $this->therapy->id, 'user_id' => $this->client->id,
            'reference' => 'listpaging_demo_'.Str::lower(Str::random(12)), 'amount' => $amount, 'currency' => 'GHS',
            'status' => $status->value,
        ]);
    }

    private function counsellor(): Counsellor
    {
        $user = $this->person(self::COUNSELLOR, 'Counsellor');
        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. ListPaging Counsellor', 'about' => 'Seeded counsellor for admin list paging (SCRUM-554).',
            'email' => $user->email, 'phone' => fake()->phoneNumber(), 'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'), 'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subMonths(2), 'verification_expires_at' => now()->addMonths(10)])->save();

        return $counsellor;
    }

    private function person(string $username, string $last): User
    {
        return User::factory()->create([
            'firstName' => 'ListPaging', 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(36)->toDateString(), 'country' => 'Ghana',
        ]);
    }
}
