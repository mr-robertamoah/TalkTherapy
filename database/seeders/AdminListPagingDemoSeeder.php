<?php

namespace Database\Seeders;

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\CounsellorRecognitionDecisionEnum;
use App\Enums\CounsellorRecognitionEventEnum;
use App\Enums\HelpRequestStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\ReportStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SafetyFlagKindEnum;
use App\Enums\SafetyFlagNoticeStateEnum;
use App\Enums\SafetyFlagOutcomeEnum;
use App\Enums\SafetyFlagStatusEnum;
use App\Enums\SafetyFlagUrgencyEnum;
use App\Enums\SuspensionScopeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\AdminContentAccess;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\CounsellorRecognition;
use App\Models\CounsellorRecognitionEvent;
use App\Models\HelpRequest;
use App\Models\HowTo;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\PlatformFeeWaiver;
use App\Models\Profession;
use App\Models\Refund;
use App\Models\Report;
use App\Models\Request;
use App\Models\SafeguardingException;
use App\Models\SafetyFlag;
use App\Models\Suspension;
use App\Models\Testimonial;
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
//
// SCRUM-555 (admin lists 2/2): more than 20 rows on each list it converted, the rest of the admin area -- skipped once
// `listpaging_demo_minor` exists, so it also runs on a database that already has the part above:
// - Counsellors: 22 "ListPaging Unverified NN" (each with a pending verification request, sent over the last 22 days)
//   and 22 "ListPaging Renewal NN" (verified, ending within the renewal window).
// - Therapies, Reports, Suspensions: 22 therapies of the demo client with the demo counsellor; 22 resolved reports
//   about them (over the last 44 days); 22 lifted suspensions of the demo client (the account is not suspended).
// - Safety alerts: 22 resolved flags on those therapies (mixed urgency, over the last 44 days).
// - Urgent help: 22 old ended/expired requests of the demo client (the archive, over the last 44 days).
// - Safeguarding exceptions: 22 ended exceptions for `listpaging_demo_minor` (15, no therapy: never "paused").
// - Testimonials, How-tos: 22 each. Read log: 22 reads by the first super administrator.
// - Recognition: last month's skipped recognition of the demo counsellor, with 22 history entries.
// - Organisation billing: 21 "List Paging Billing NN" organisations, billing-suspended.
// Users (well over 20 with the rest of the seed) and Organisations ("List Paging Demo Clinic" above) need nothing more.
class AdminListPagingDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const OWNER = 'listpaging_demo_owner';

    public const MINOR = 'listpaging_demo_minor';

    public const CLIENT = 'listpaging_demo_client';

    public const COUNSELLOR = 'listpaging_demo_counsellor';

    public const CLINIC = 'List Paging Demo Clinic';

    private const ROWS = 22;

    private User $client;

    private Counsellor $counsellor;

    private Therapy $therapy;

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        if (! User::query()->where('username', self::OWNER)->exists()) {
            DB::transaction(fn () => $this->seed());
        }

        // SCRUM-555's lists, on their own guard (a database seeded with the part above gets them too).
        if (! User::query()->where('username', self::MINOR)->exists()) {
            DB::transaction(fn () => $this->seedAdminLists());
        }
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

    // SCRUM-555: the rest of the admin lists (see the top comment).
    private function seedAdminLists(): void
    {
        $this->client = User::query()->where('username', self::CLIENT)->firstOrFail();
        $this->counsellor = Counsellor::query()->whereHas('user', fn ($query) => $query->where('username', self::COUNSELLOR))->firstOrFail();
        $admin = User::query()->whereSuperAdmin()->orderBy('id')->first() ?? $this->client;
        $minor = $this->person(self::MINOR, 'Minor');
        $minor->forceFill(['dob' => now()->subYears(15)->toDateString()])->save();

        foreach (range(1, self::ROWS) as $i) {
            $number = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $this->verificationRequest($number, now()->subDays($i));
            $this->listCounsellor("ListPaging Renewal {$number}", ['verified_at' => now()->subYear(), 'verification_expires_at' => now()->addDays(10 + $i % 10)]);

            $therapy = $this->client->addedTherapies()->create([
                'name' => "List Paging Therapy {$number}", 'background_story' => 'Seeded for admin list paging (SCRUM-555).',
                'counsellor_id' => $this->counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
                'payment_type' => TherapyPaymentTypeEnum::free->value, 'allow_in_person' => false, 'anonymous' => false,
                'public' => false, 'status' => $i % 2 ? TherapyStatusEnum::ended->value : TherapyStatusEnum::in_session->value,
            ]);
            $at = now()->subDays($i * 2);
            $report = $this->report($therapy, $at);
            $this->liftedSuspension($report, $admin, $at);
            $this->resolvedFlag($therapy, $i, $at);
            $this->oldHelpRequest($i, $at);
            $this->endedException($minor, $admin, $at);

            $testimonial = new Testimonial(['content' => "Seeded testimonial {$number} (SCRUM-555): it helped.", 'use' => $i % 3 === 0]);
            $testimonial->addedby()->associate($this->client);
            $testimonial->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

            HowTo::query()->forceCreate(['name' => "List Paging How-to {$number}", 'description' => 'Seeded (SCRUM-555).', 'page' => 'Home', 'user_id' => $admin->id]);
            AdminContentAccess::query()->create(['admin_user_id' => $admin->id, 'resource' => AdminContentAccess::THERAPY, 'subject_type' => Therapy::class, 'subject_id' => $therapy->id]);
        }

        $this->recognitionHistory($admin);

        foreach (range(1, 21) as $i) {
            Organization::factory()->create([
                'name' => self::CLINIC.' Billing '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'is_provider' => true,
                'billing_suspended_at' => now()->subDays($i), 'billing_suspension_reason' => 'Seeded failed settlement (SCRUM-555).',
            ]);
        }
    }

    private function listCounsellor(string $name, array $verification): Counsellor
    {
        $user = User::factory()->create(['firstName' => 'ListPaging', 'lastName' => 'Counsellor', 'password' => Hash::make('password'), 'email_verified_at' => now(), 'dob' => now()->subYears(40)->toDateString()]);
        $counsellor = $user->counsellor()->create([
            'name' => $name, 'about' => 'Seeded counsellor for admin list paging (SCRUM-555).', 'email' => $user->email,
            'email_verified_at' => now(), 'profession_id' => Profession::query()->orderBy('id')->value('id'),
        ]);
        $counsellor->forceFill($verification)->save();

        return $counsellor;
    }

    private function verificationRequest(string $number, $at): void
    {
        $counsellor = $this->listCounsellor("ListPaging Unverified {$number}", ['verified_at' => null, 'verification_expires_at' => null]);
        $request = new Request(['type' => RequestTypeEnum::counsellor->value, 'status' => 'PENDING', 'data' => []]);
        $request->from()->associate($counsellor);
        $request->for()->associate($counsellor);
        $request->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
    }

    private function report(Therapy $therapy, $at): Report
    {
        $report = new Report(['description' => 'Seeded report (SCRUM-555).']);
        $report->addedby()->associate($this->client);
        $report->reportable()->associate($therapy);
        $report->save();
        $report->forceFill(['status' => ReportStatusEnum::resolved->value, 'created_at' => $at, 'updated_at' => $at])->save();

        return $report;
    }

    private function liftedSuspension(Report $report, User $admin, $at): void
    {
        Suspension::query()->forceCreate([
            'user_id' => $this->client->id, 'report_id' => $report->id, 'scope' => SuspensionScopeEnum::counsellor->value,
            'public_reason' => 'Seeded (SCRUM-555).', 'starts_at' => $at, 'ends_at' => $at->copy()->addDays(7), 'created_by' => $admin->id,
            'lifted_at' => $at->copy()->addDay(), 'lifted_by' => $admin->id, 'lift_reason' => 'Seeded.', 'end_processed_at' => $at->copy()->addDay(),
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function resolvedFlag(Therapy $therapy, int $i, $at): void
    {
        $flag = new SafetyFlag;
        $flag->forceFill([
            'flaggable_type' => Therapy::class, 'flaggable_id' => $therapy->id, 'kind' => SafetyFlagKindEnum::therapy->value,
            'client_user_id' => $this->client->id, 'counsellor_id' => $this->counsellor->id,
            'urgency' => SafetyFlagUrgencyEnum::cases()[$i % 3]->value, 'reason' => 'Seeded (SCRUM-555).',
            'discussed_with_client' => 'YES', 'status' => SafetyFlagStatusEnum::resolved->value, 'resolved_at' => $at->copy()->addHour(),
            'outcome' => SafetyFlagOutcomeEnum::referred->value, 'client_notice_state' => SafetyFlagNoticeStateEnum::sent->value,
            'guardian_notice_state' => SafetyFlagNoticeStateEnum::notApplicable->value, 'country_code' => 'GH',
            'created_at' => $at, 'updated_at' => $at,
        ])->save();
    }

    private function oldHelpRequest(int $i, $at): void
    {
        $help = new HelpRequest;
        $help->forceFill([
            'user_id' => $this->client->id, 'status' => $i % 2 ? HelpRequestStatusEnum::ended->value : HelpRequestStatusEnum::expired->value,
            'counsellor_id' => $i % 2 ? $this->counsellor->id : null, 'country_code' => 'GH',
            'ended_at' => $at->copy()->addMinutes(20), 'ended_by' => $i % 2 ? 'person' : null, 'transcript_deleted_at' => $at->copy()->addMinutes(30),
            'created_at' => $at, 'updated_at' => $at,
        ])->save();
    }

    private function endedException(User $minor, User $admin, $at): void
    {
        SafeguardingException::query()->forceCreate([
            'ward_id' => $minor->id, 'granted_by' => $admin->id, 'reason' => 'Seeded (SCRUM-555).',
            'starts_at' => $at, 'ends_at' => $at->copy()->addDay(), 'end_processed_at' => $at->copy()->addDay(),
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function recognitionHistory(User $admin): void
    {
        $recognition = CounsellorRecognition::query()->forceCreate([
            'counsellor_id' => $this->counsellor->id, 'month' => CounsellorRecognition::decidableMonths()[0]->format('Y-m-d'),
            'decision' => CounsellorRecognitionDecisionEnum::skipped->value, 'decided_by_id' => $admin->id, 'decided_at' => now(),
        ]);

        foreach (range(1, self::ROWS) as $i) {
            CounsellorRecognitionEvent::query()->forceCreate([
                'recognition_id' => $recognition->id, 'user_id' => $admin->id,
                'event' => $i % 2 ? CounsellorRecognitionEventEnum::skipped->value : CounsellorRecognitionEventEnum::approved->value,
                'data' => $i % 2 ? ['from' => 'approved'] : null,
            ]);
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
