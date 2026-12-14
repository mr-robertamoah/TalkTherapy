<?php

namespace Database\Seeders;

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\PayoutDestinationTypeEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\PlatformFeeWaiver;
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

// SCRUM-532: a counsellor's earnings and payouts history with something in every state. Passwords: "password".
// - earnings_history_demo_counsellor (a GHS Mobile Money payout destination), 14 earnings over the last year (two
//   pages): paid out in two succeeded payouts, one back to pending after a failed payout, two in a payout still
//   processing, pending in GHS and in USD (not withdrawable to a GHS destination), one reversed after a refund, one
//   commission-free, from a named client, an anonymous client, a group and an organisation. /counsellor/{id}/earnings.
// - earnings_history_demo_client and earnings_history_demo_anon_client: the clients (never named on an earning).
// Safe to run again: skipped once earnings_history_demo_counsellor exists.
class CounsellorEarningHistoryDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const THERAPY_NAME = 'Earnings History Demo -- private therapy name (never shown on an earning)';

    public function run(): void
    {
        if ($this->refusedHere() || User::query()->where('username', 'earnings_history_demo_counsellor')->exists()) {
            return;
        }

        DB::transaction(function () {
            $counsellor = $this->counsellor();
            $client = $this->person('earnings_history_demo_client', 'EarningsHistory', 'Client', 30);
            $anonClient = $this->person('earnings_history_demo_anon_client', 'EarningsHistory', 'AnonClient', 27);
            $organization = Organization::factory()->create([
                'name' => 'Earnings History Demo Org', 'is_consumer' => true, 'is_provider' => false, 'verified_at' => now(),
            ]);

            $therapy = $this->therapy($client, $counsellor);
            $anonymous = $this->therapy($anonClient, $counsellor, ['anonymous' => true]);
            $group = $this->group($client, $counsellor);
            // Ended long ago and only this counsellor's, so it changes nothing today.
            $waiver = (new PlatformFeeWaiver(['starts_at' => now()->subMonths(7), 'ends_at' => now()->subMonths(5), 'reason' => 'Seeded (SCRUM-532).']))
                ->forceFill(['counsellor_id' => $counsellor->id]);
            $waiver->save();

            // Paid out, 10 months ago.
            $first = $this->payout($counsellor, CounsellorPayoutStatusEnum::succeeded, now()->subMonths(10));
            foreach ([12, 11, 11] as $monthsAgo) {
                $this->earning($counsellor, $client, $therapy, 15000, now()->subMonths($monthsAgo), CounsellorEarningStatusEnum::paidOut, payout: $first);
            }

            // Paid out, 5 months ago: a group place, an anonymous client, and one made commission-free.
            $second = $this->payout($counsellor, CounsellorPayoutStatusEnum::succeeded, now()->subMonths(5));
            $this->earning($counsellor, $client, $group, 4000, now()->subMonths(8), CounsellorEarningStatusEnum::paidOut, payout: $second);
            $this->earning($counsellor, $anonClient, $anonymous, 12000, now()->subMonths(7), CounsellorEarningStatusEnum::paidOut, payout: $second);
            $this->earning($counsellor, $client, $therapy, 15000, now()->subMonths(6), CounsellorEarningStatusEnum::paidOut, payout: $second, waiver: $waiver);

            // Reversed: an organisation's charge, refunded before it was paid out.
            $reversed = $this->earning($counsellor, $client, $therapy, 20000, now()->subMonths(4), CounsellorEarningStatusEnum::reversed, organization: $organization);
            $this->refund($reversed->transaction, now()->subMonths(4)->addDays(3));
            $reversed->statusHistories()->create([
                'status' => CounsellorEarningStatusEnum::reversed->value, 'source' => 'REFUND_RECONCILIATION',
                'message' => 'Seeded (SCRUM-532): reversed after the organisation\'s refund.',
            ]);

            // A failed payout: its earning went back to pending, still pointing at it.
            $failed = $this->payout($counsellor, CounsellorPayoutStatusEnum::failed, now()->subMonths(2));
            $this->earning($counsellor, $anonClient, $anonymous, 12000, now()->subMonths(3), CounsellorEarningStatusEnum::pending, payout: $failed);

            // Pending, in GHS (one paid by the organisation) and in USD.
            $this->earning($counsellor, $client, $therapy, 15000, now()->subMonth(), CounsellorEarningStatusEnum::pending, organization: $organization);
            $this->earning($counsellor, $client, $therapy, 15000, now()->subWeeks(3), CounsellorEarningStatusEnum::pending);
            $this->earning($counsellor, $client, $therapy, 5000, now()->subWeeks(2), CounsellorEarningStatusEnum::pending, currency: 'USD');
            $this->earning($counsellor, $anonClient, $anonymous, 3000, now()->subWeek(), CounsellorEarningStatusEnum::pending, currency: 'USD');

            // Being paid out right now.
            $processing = $this->payout($counsellor, CounsellorPayoutStatusEnum::processing, now()->subDays(3));
            $this->earning($counsellor, $client, $therapy, 15000, now()->subDays(10), CounsellorEarningStatusEnum::processing, payout: $processing);
            $this->earning($counsellor, $client, $group, 4000, now()->subDays(5), CounsellorEarningStatusEnum::processing, payout: $processing);

            foreach ([$first, $second, $failed, $processing] as $payout) {
                $payout->update(['amount' => (int) $payout->earnings()->sum('net_amount')]);
            }
        });
    }

    private function earning(
        Counsellor $counsellor,
        User $payer,
        Therapy|GroupTherapy $for,
        int $gross,
        CarbonInterface $at,
        CounsellorEarningStatusEnum $status,
        ?CounsellorPayout $payout = null,
        ?Organization $organization = null,
        ?PlatformFeeWaiver $waiver = null,
        string $currency = 'GHS',
    ): CounsellorEarning {
        $transaction = Transaction::query()->create([
            'for_type' => $for::class, 'for_id' => $for->id, 'user_id' => $payer->id, 'organization_id' => $organization?->id,
            'reference' => 'earnings_history_demo_'.Str::lower(Str::random(12)), 'amount' => $gross, 'currency' => $currency,
            'status' => TransactionStatusEnum::success->value,
        ]);
        $transaction->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        $fee = (int) round($gross * 0.1);
        $earning = CounsellorEarning::query()->create([
            'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id, 'counsellor_payout_id' => $payout?->id,
            'gross_amount' => $gross, 'fee_amount' => $waiver ? 0 : $fee, 'net_amount' => $waiver ? $gross : $gross - $fee,
            'waived_fee_amount' => $waiver ? $fee : 0, 'platform_fee_waiver_id' => $waiver?->id,
            'currency' => $currency, 'status' => $status->value,
        ]);
        $earning->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        return $earning;
    }

    private function payout(Counsellor $counsellor, CounsellorPayoutStatusEnum $status, CarbonInterface $at): CounsellorPayout
    {
        $payout = CounsellorPayout::query()->create([
            'counsellor_id' => $counsellor->id, 'initiated_by_id' => $counsellor->user_id,
            'reference' => 'payout_earnings_history_demo_'.Str::lower(Str::random(12)), 'amount' => 0, 'currency' => 'GHS',
            'status' => $status->value,
        ]);
        $payout->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        return $payout;
    }

    private function refund(Transaction $transaction, CarbonInterface $at): void
    {
        $refund = Refund::query()->create([
            'transaction_id' => $transaction->id, 'requested_by_id' => $transaction->user_id,
            'reference' => 'earnings_history_demo_refund_'.Str::lower(Str::random(10)), 'amount' => $transaction->amount,
            'currency' => $transaction->currency, 'reason' => 'Seeded (SCRUM-532) -- never shown on an earning.',
            'status' => RefundStatusEnum::success->value,
        ]);
        $refund->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
    }

    private function person(string $username, string $first, string $last, int $age): User
    {
        return User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears($age)->subMonth()->toDateString(),
        ]);
    }

    private function counsellor(): Counsellor
    {
        $user = $this->person('earnings_history_demo_counsellor', 'EarningsHistory', 'Counsellor', 39);

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. EarningsHistory Counsellor',
            'about' => 'Seeded counsellor for the earnings and payouts history (SCRUM-532).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subYear(), 'verification_expires_at' => now()->addYear()])->save();

        $counsellor->payoutAccount()->create([
            'type' => PayoutDestinationTypeEnum::mobileMoney->value, 'bank_code' => 'MTN', 'bank_name' => 'MTN Mobile Money',
            'account_name' => 'EarningsHistory Counsellor', 'masked_account_number' => '****1234',
            'recipient_code' => 'RCP_earnings_history_demo_'.Str::lower(Str::random(10)), 'currency' => 'GHS',
        ]);

        return $counsellor;
    }

    private function therapy(User $client, Counsellor $counsellor, array $attributes = []): Therapy
    {
        return $client->addedTherapies()->create([
            'name' => self::THERAPY_NAME, 'background_story' => 'Seeded for the earnings history (SCRUM-532).',
            'counsellor_id' => $counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => false, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => 150, 'currency' => 'GHS', 'per' => 'PER_THERAPY'],
            ...$attributes,
        ]);
    }

    private function group(User $client, Counsellor $counsellor): GroupTherapy
    {
        $group = new GroupTherapy([
            'name' => 'Earnings History Demo -- private group name', 'about' => 'Seeded group (SCRUM-532).',
            'session_type' => TherapySessionTypeEnum::once->value, 'payment_type' => TherapyPaymentTypeEnum::paid->value,
            'status' => TherapyStatusEnum::in_session->value, 'public' => false, 'anonymous' => false,
            'allow_anyone' => false, 'allow_in_person' => false, 'max_users' => 10,
            'payment_data' => ['amount' => 40, 'currency' => 'GHS', 'per' => 'PER_THERAPY'],
        ]);
        $group->addedby()->associate($counsellor->user);
        $group->save();
        DB::table('group_therapy_user')->insert(['group_therapy_id' => $group->id, 'user_id' => $client->id, 'anonymous' => false, 'created_at' => now()->subMonths(9), 'updated_at' => now()->subMonths(9)]);

        return $group;
    }
}
