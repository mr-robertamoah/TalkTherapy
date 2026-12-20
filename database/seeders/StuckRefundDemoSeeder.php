<?php

namespace Database\Seeders;

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\Profession;
use App\Models\Refund;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-549: refunds for trying the stuck-refund sweep (`php artisan payments:alert-stuck-refunds`). Passwords:
// "password". stuckrefund_demo_client paid stuckrefund_demo_counsellor ("Dr. StuckRefund Counsellor") twice for
// "Stuck Refund Demo Therapy"; both payments have a refund in progress, so both counsellor earnings are held:
// - REFERENCE_STUCK: GHS 120.00, PROCESSING, approved 5 days ago -- past the default 3-day threshold. No Paystack refund
//   id, so the sweep doesn't call Paystack for it: it alerts the platform administrators (once).
// - REFERENCE_RECENT: GHS 80.00, PENDING, approved 1 day ago -- under the threshold, left alone.
// Running this again puts both back as they were (status, age, never alerted), so the alert can be tried again.
// Rows are inserted directly; nothing calls Paystack.
class StuckRefundDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const CLIENT = 'stuckrefund_demo_client';

    public const COUNSELLOR = 'stuckrefund_demo_counsellor';

    public const THERAPY = 'Stuck Refund Demo Therapy';

    public const REFERENCE_STUCK = 'stuckrefund_demo_refund_stuck';

    public const REFERENCE_RECENT = 'stuckrefund_demo_refund_recent';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        DB::transaction(function () {
            $counsellor = $this->counsellor();
            $client = $this->person(self::CLIENT, 'StuckRefund', 'Client', 34);
            $therapy = Therapy::query()->where('counsellor_id', $counsellor->id)->where('name', self::THERAPY)->first()
                ?? $client->addedTherapies()->create([
                    'name' => self::THERAPY,
                    'background_story' => 'Seeded therapy whose payments have refunds in progress, for the stuck-refund alert (SCRUM-549).',
                    'counsellor_id' => $counsellor->id,
                    'session_type' => 'ONCE',
                    'payment_type' => 'PAID',
                    'payment_data' => ['amount' => 120, 'currency' => 'GHS', 'per' => 'PER_THERAPY'],
                    'allow_in_person' => false,
                    'anonymous' => false,
                    'public' => false,
                    'client_was_minor_at_creation' => false,
                    'status' => TherapyStatusEnum::in_session->value,
                ]);

            $this->refundInProgress($client, $counsellor, $therapy, self::REFERENCE_STUCK, 12000, RefundStatusEnum::processing, 5);
            $this->refundInProgress($client, $counsellor, $therapy, self::REFERENCE_RECENT, 8000, RefundStatusEnum::pending, 1);
        });
    }

    // A paid payment, its held counsellor earning and its refund -- found by the refund's reference and reset, or made.
    private function refundInProgress(User $client, Counsellor $counsellor, Therapy $therapy, string $reference, int $amount, RefundStatusEnum $status, int $daysAgo): void
    {
        $refund = Refund::query()->where('reference', $reference)->first();

        if (! $refund) {
            $transaction = Transaction::query()->create([
                'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id,
                'reference' => $reference.'_payment', 'amount' => $amount, 'currency' => 'GHS',
                'status' => TransactionStatusEnum::success->value,
            ]);
            $transaction->forceFill(['created_at' => now()->subDays($daysAgo + 1), 'updated_at' => now()->subDays($daysAgo + 1)])->saveQuietly();

            $fee = intdiv($amount, 10);
            CounsellorEarning::query()->create([
                'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id,
                'gross_amount' => $amount, 'fee_amount' => $fee, 'net_amount' => $amount - $fee,
                'currency' => 'GHS', 'status' => CounsellorEarningStatusEnum::pending->value,
            ]);

            $refund = Refund::query()->create([
                'transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'reference' => $reference,
                'amount' => $amount, 'currency' => 'GHS', 'reason' => 'Seeded (SCRUM-549) -- never shown in the alert.',
                'status' => $status->value,
            ]);
        }

        $refund->forceFill([
            'status' => $status->value,
            'paystack_refund_id' => null,
            'stuck_alerted_at' => null,
            'created_at' => now()->subDays($daysAgo),
            'updated_at' => now()->subDays($daysAgo),
        ])->saveQuietly();
    }

    private function person(string $username, string $first, string $last, int $age): User
    {
        return User::query()->where('username', $username)->first() ?? User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears($age)->toDateString(), 'country' => 'Ghana',
        ]);
    }

    private function counsellor(): Counsellor
    {
        $user = $this->person(self::COUNSELLOR, 'StuckRefund', 'Counsellor', 42);

        if ($user->counsellor) {
            return $user->counsellor;
        }

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. StuckRefund Counsellor',
            'about' => 'Seeded counsellor whose earnings are held by refunds in progress (SCRUM-549).',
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
}
