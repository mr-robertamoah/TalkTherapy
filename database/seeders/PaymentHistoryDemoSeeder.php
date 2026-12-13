<?php

namespace Database\Seeders;

use App\Enums\RefundStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\Profession;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// SCRUM-530 / SCRUM-534: payment history pages with something in every state. Passwords: "password".
// - payment_history_demo_client: an adult with 12 payments over the last year (more than one page) -- paid, failed,
//   abandoned, pending, refunded, a refund in progress, one an organisation paid ("Paid by your organisation", no
//   amount), for a therapy, a session and a group. /payments.
// - payment_history_demo_guardian: an active guardian of
//   - payment_history_demo_ward (15): paid, failed and refunded payments for an anonymous therapy whose name must
//     never show -- /guardian/wards/{id}/payments, linked from the guardian's profile;
//   - payment_history_demo_adult_ward (19): a guardianship left over from their minority, with a payment -- no link,
//     and their payments page is a 404.
// - payment_history_demo_counsellor: the counsellor of all of it (named in "Therapy with ...").
// Safe to run again: skipped once payment_history_demo_client exists.
class PaymentHistoryDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const THERAPY_NAME = 'Payment History Demo -- private therapy name (never shown on a payment row)';

    public function run(): void
    {
        if ($this->refusedHere() || User::query()->where('username', 'payment_history_demo_client')->exists()) {
            return;
        }

        DB::transaction(function () {
            $counsellor = $this->counsellor();
            $client = $this->person('payment_history_demo_client', 'PaymentHistory', 'Client', 32);
            $this->clientPayments($client, $counsellor);

            $guardian = $this->person('payment_history_demo_guardian', 'PaymentHistory', 'Guardian', 44);
            $ward = $this->person('payment_history_demo_ward', 'PaymentHistory', 'Ward', 15);
            $adultWard = $this->person('payment_history_demo_adult_ward', 'PaymentHistory', 'AdultWard', 19);
            Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => true]);
            Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $adultWard->id, 'ward_was_minor_at_creation' => true]);

            $wardTherapy = $this->therapy($ward, $counsellor, ['anonymous' => true]);
            $this->pay($ward, $wardTherapy, 8000, TransactionStatusEnum::success, now()->subMonths(2));
            $this->pay($ward, $wardTherapy, 8000, TransactionStatusEnum::failed, now()->subMonths(2)->subDay());
            $this->refund($this->pay($ward, $wardTherapy, 8000, TransactionStatusEnum::success, now()->subMonth()), RefundStatusEnum::success, now()->subWeeks(3));

            $this->pay($adultWard, $this->therapy($adultWard, $counsellor), 9000, TransactionStatusEnum::success, now()->subWeeks(2));
        });
    }

    private function clientPayments(User $client, Counsellor $counsellor): void
    {
        $therapy = $this->therapy($client, $counsellor);
        $anonymous = $this->therapy($client, $counsellor, ['anonymous' => true]);
        $session = $this->session($this->therapy($client, $counsellor, ['payment_data' => ['amount' => 60, 'currency' => 'GHS', 'per' => 'PER_SESSION']]));
        $group = $this->group($client, $counsellor);
        $organization = Organization::factory()->create([
            'name' => 'Payment History Demo Org', 'is_consumer' => true, 'is_provider' => false, 'verified_at' => now(),
        ]);

        $this->pay($client, $therapy, 15000, TransactionStatusEnum::success, now()->subMonths(11));
        $this->pay($client, $therapy, 15000, TransactionStatusEnum::failed, now()->subMonths(10));
        $this->refund($this->pay($client, $therapy, 15000, TransactionStatusEnum::success, now()->subMonths(9)), RefundStatusEnum::success, now()->subMonths(9)->addDays(4));
        $this->pay($client, $anonymous, 12000, TransactionStatusEnum::abandoned, now()->subMonths(8));
        $this->pay($client, $anonymous, 12000, TransactionStatusEnum::success, now()->subMonths(7));
        $this->pay($client, $session, 6000, TransactionStatusEnum::success, now()->subMonths(6));
        $this->pay($client, $group, 4000, TransactionStatusEnum::success, now()->subMonths(5));
        $this->pay($client, $therapy, 20000, TransactionStatusEnum::success, now()->subMonths(4), $organization);
        $this->refund($this->pay($client, $session, 6000, TransactionStatusEnum::success, now()->subMonths(3)), RefundStatusEnum::processing, now()->subMonths(3)->addDay());
        $this->pay($client, $session, 6000, TransactionStatusEnum::failed, now()->subMonths(2));
        $this->pay($client, $session, 6000, TransactionStatusEnum::success, now()->subMonth());
        $this->pay($client, $therapy, 15000, TransactionStatusEnum::pending, now()->subDays(2));
    }

    private function pay(User $payer, Therapy|Session|GroupTherapy $for, int $amount, TransactionStatusEnum $status, CarbonInterface $at, ?Organization $organization = null): Transaction
    {
        $transaction = Transaction::query()->create([
            'for_type' => $for::class, 'for_id' => $for->id, 'user_id' => $payer->id,
            'organization_id' => $organization?->id,
            'reference' => 'payment_history_demo_'.Str::lower(Str::random(12)), 'amount' => $amount, 'currency' => 'GHS',
            'status' => $status->value,
        ]);
        $transaction->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        return $transaction;
    }

    private function refund(Transaction $transaction, RefundStatusEnum $status, CarbonInterface $at): void
    {
        $refund = Refund::query()->create([
            'transaction_id' => $transaction->id, 'requested_by_id' => $transaction->user_id,
            'reference' => 'payment_history_demo_refund_'.Str::lower(Str::random(10)), 'amount' => $transaction->amount,
            'currency' => $transaction->currency, 'reason' => 'Seeded (SCRUM-530) -- never shown on a payment row.',
            'status' => $status->value,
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
        $user = $this->person('payment_history_demo_counsellor', 'PaymentHistory', 'Counsellor', 41);

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. PaymentHistory Counsellor',
            'about' => 'Seeded counsellor for the payment history pages (SCRUM-530/534).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subYear(), 'verification_expires_at' => now()->addYear()])->save();

        return $counsellor;
    }

    private function therapy(User $client, Counsellor $counsellor, array $attributes = []): Therapy
    {
        return $client->addedTherapies()->create([
            'name' => self::THERAPY_NAME, 'background_story' => 'Seeded for the payment history pages (SCRUM-530/534).',
            'counsellor_id' => $counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => false, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => 150, 'currency' => 'GHS', 'per' => 'PER_THERAPY'],
            ...$attributes,
        ]);
    }

    private function session(Therapy $therapy): Session
    {
        $session = $therapy->counsellor->addedSessions()->make([
            'name' => 'Payment History Demo -- private session name', 'about' => 'Seeded (SCRUM-530).',
            'start_time' => now()->subMonths(6), 'end_time' => now()->subMonths(6)->addHour(),
            'type' => SessionTypeEnum::online->value, 'status' => SessionStatusEnum::held->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value,
        ]);
        $session->for()->associate($therapy);
        $session->save();

        return $session;
    }

    private function group(User $client, Counsellor $counsellor): GroupTherapy
    {
        $group = new GroupTherapy([
            'name' => 'Payment History Demo -- private group name', 'about' => 'Seeded group (SCRUM-530).',
            'session_type' => TherapySessionTypeEnum::once->value, 'payment_type' => TherapyPaymentTypeEnum::paid->value,
            'status' => TherapyStatusEnum::in_session->value, 'public' => false, 'anonymous' => false,
            'allow_anyone' => false, 'allow_in_person' => false, 'max_users' => 10,
            'payment_data' => ['amount' => 40, 'currency' => 'GHS', 'per' => 'PER_THERAPY'],
        ]);
        $group->addedby()->associate($counsellor->user);
        $group->save();
        DB::table('group_therapy_user')->insert(['group_therapy_id' => $group->id, 'user_id' => $client->id, 'anonymous' => false, 'created_at' => now()->subMonths(5), 'updated_at' => now()->subMonths(5)]);

        return $group;
    }
}
