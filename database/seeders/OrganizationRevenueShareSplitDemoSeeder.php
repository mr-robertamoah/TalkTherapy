<?php

namespace Database\Seeders;

use App\Actions\Transaction\GenerateCounsellorEarningsAction;
use App\Actions\Transaction\ReconcileRefundedTransactionEarningsAction;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\Profession;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// SCRUM-542 (P8-2): a provider organisation's revenue share split off its counsellor's personal-payment earnings.
// All adults; passwords: "password".
// - "Revenue Share Split Demo Clinic" (verified, provider): owner `revshare_split_demo_owner`.
// - `revshare_split_demo_counsellor` (Dr. RevShareSplit Counsellor): ACTIVE there, terms free with a 20% share, in
//   effect from a month ago. Paid by `revshare_split_demo_client`, the client's own card:
//   - GHS 150.00 for a therapy -- fee 15.00, clinic 27.00, counsellor 108.00;
//   - GHS 80.00 for a session -- fee 8.00, clinic 14.40, counsellor 57.60;
//   - GHS 100.00 for the therapy again, refunded -- fee 10.00, clinic 18.00, counsellor 72.00. The counsellor's
//     earning and the clinic's share are both REVERSED (SCRUM-543 / P8-3), each with a REFUND_RECONCILIATION history row.
//   (Figures at the default 10% platform fee with no commission-free period running when seeded.)
//
// The earnings are made by the real GenerateCounsellorEarningsAction with the split switched on for this seeder only
// (whatever PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED says), so the seed shows what the code writes. The refund goes through
// ReconcileRefundedTransactionEarningsAction, as a successful refund does (both shares were PENDING, so nobody is
// notified). Skipped once the counsellor exists.
class OrganizationRevenueShareSplitDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const CLINIC = 'Revenue Share Split Demo Clinic';

    public function run(): void
    {
        if ($this->refusedHere() || User::query()->where('username', 'revshare_split_demo_counsellor')->exists()) {
            return;
        }

        // SCRUM-600: and organisations on (the revenue share is a sub-flag of them).
        $enabled = config('payments.organization_revenue_share.enabled');
        $organizations = config('organization.enabled');
        config(['payments.organization_revenue_share.enabled' => true, 'organization.enabled' => true]);

        try {
            DB::transaction(fn () => $this->seed());
        } finally {
            config(['payments.organization_revenue_share.enabled' => $enabled, 'organization.enabled' => $organizations]);
        }
    }

    private function seed(): void
    {
        $owner = $this->person('revshare_split_demo_owner', 'Owner');
        $client = $this->person('revshare_split_demo_client', 'Client');
        $counsellor = $this->counsellor();
        $clinic = $this->clinic($owner);

        $affiliation = OrganizationCounsellor::query()->create([
            'organization_id' => $clinic->id, 'counsellor_id' => $counsellor->id,
            'status' => OrganizationCounsellorStatusEnum::active->value, 'source' => 'INVITED',
        ]);
        $affiliation->compensations()->create([
            'set_by_id' => $owner->id,
            'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
            'revenue_share_bps' => 2000,
            'effective_from' => now()->subMonth(),
        ]);

        $therapy = $this->therapy($client, $counsellor);
        $session = $this->session($counsellor, $therapy);

        $this->pay($client, $therapy, 15000);
        $this->pay($client, $session, 8000);
        $refunded = $this->pay($client, $therapy, 10000);

        Refund::query()->create([
            'transaction_id' => $refunded->id, 'requested_by_id' => $client->id,
            'reference' => 'revshare_split_demo_refund_'.Str::lower(Str::random(10)), 'amount' => $refunded->amount,
            'currency' => $refunded->currency, 'reason' => 'Seeded (SCRUM-542).',
            'status' => RefundStatusEnum::success->value,
        ]);
        ReconcileRefundedTransactionEarningsAction::new()->execute($refunded);
    }

    // A successful payment by the client's own card, and its earning as a successful payment generates it.
    private function pay(User $client, Therapy|Session $for, int $amount): Transaction
    {
        $transaction = Transaction::query()->create([
            'for_type' => $for::class, 'for_id' => $for->id, 'user_id' => $client->id,
            'reference' => 'revshare_split_demo_'.Str::lower(Str::random(12)), 'amount' => $amount, 'currency' => 'GHS',
            'status' => TransactionStatusEnum::success->value,
        ]);

        GenerateCounsellorEarningsAction::new()->execute($transaction);

        return $transaction;
    }

    private function clinic(User $owner): Organization
    {
        $clinic = Organization::factory()->create([
            'name' => self::CLINIC,
            'legal_name' => self::CLINIC.' Ltd',
            'registration_number' => 'REG-REVSHARE-SPLIT-001',
            'description' => 'Seeded provider organisation taking a revenue share (SCRUM-542).',
            'email' => 'revenue.share.split.demo.clinic@example.com',
            'is_provider' => true,
            'is_consumer' => false,
            'self_apply_enabled' => false,
            'verified_at' => now()->subMonths(2),
        ]);
        $clinic->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

        return $clinic;
    }

    private function person(string $username, string $last): User
    {
        return User::factory()->create([
            'firstName' => 'RevShareSplit', 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(34)->toDateString(), 'country' => 'Ghana',
        ]);
    }

    private function counsellor(): Counsellor
    {
        $user = $this->person('revshare_split_demo_counsellor', 'Counsellor');

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. RevShareSplit Counsellor',
            'about' => 'Seeded counsellor whose clinic takes a 20% revenue share (SCRUM-542).',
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

    private function therapy(User $client, Counsellor $counsellor): Therapy
    {
        return $client->addedTherapies()->create([
            'name' => 'Revenue Share Split Demo Therapy', 'background_story' => 'Seeded for the revenue-share split (SCRUM-542).',
            'counsellor_id' => $counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => false, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => 150, 'currency' => 'GHS', 'per' => TherapyPerPaymentEnum::therapy->value],
        ]);
    }

    private function session(Counsellor $counsellor, Therapy $therapy): Session
    {
        $session = $counsellor->addedSessions()->make([
            'name' => 'Revenue Share Split Demo Session',
            'about' => 'Seeded paid session (SCRUM-542).',
            'type' => SessionTypeEnum::online->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value,
        ]);
        $start = now()->subDays(3)->setTime(10, 0);
        $session->forceFill([
            'status' => SessionStatusEnum::held->value,
            'start_time' => $start->copy()->utc(),
            'end_time' => $start->copy()->addHour()->utc(),
            'ended_at' => $start->copy()->addHour()->utc(),
        ]);
        $session->for()->associate($therapy);
        $session->save();

        return $session;
    }
}
