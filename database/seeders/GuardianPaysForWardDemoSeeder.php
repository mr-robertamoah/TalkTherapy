<?php

namespace Database\Seeders;

use App\Actions\Transaction\RequestRefundAction;
use App\Actions\Transaction\VerifyPaystackTransactionAction;
use App\DTOs\TransactionDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\Profession;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use App\Support\SimulatedPayments;
use Illuminate\Database\Seeder;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

// SCRUM-623 (SCRUM-593 M5): a guardian paying for their minor ward's place. Passwords: "password".
// - guardpay_demo_guardian (Adwoa GuardPay, 44): an active guardian of both wards below. /guardian/wards shows "Pay for
//   Kojo" (four cards) and "Pay for Efua" ("Nothing to pay for right now.").
// - guardpay_demo_ward (Kojo GuardPay, 15), with Dr. GuardPay Counsellor -- still to pay, each payable by the guardian:
//   - "Guardian Pays Demo -- 1:1 To Pay": a 1:1 therapy, GHS 120 for the whole therapy;
//   - "Guardian Pays Demo -- Ask a Guardian": a 1:1 therapy, GHS 60, NOT simulated -- the ward's "Ask a guardian to pay"
//     button (SCRUM-624) shows on it; paying for it goes to the real (test) checkout unless PAYMENTS_SIMULATED is on;
//   - "Guardian Pays Demo -- Members-only Group": a private group the counsellor made, GHS 80 per place for the whole
//     group -- the guardian can't open it, so the card is all they see of it;
//   - "Guardian Pays Demo -- Per-session Group": GHS 40 a session, with an online session in three days.
//   Already paid by the guardian (simulated, through the real checkout): "Guardian Pays Demo -- Paid By Guardian" (GHS
//   100, nothing asked about it -- refundable) and "Guardian Pays Demo -- Refund Requested" (GHS 90, the guardian's
//   refund request waiting for an administrator).
// - guardpay_demo_covered_ward (Efua GuardPay, 14): a member of "Guardian Pays Demo Organisation" on its retainer, in a 1:1 therapy with
//   its counsellor (Dr. GuardPay OrgCounsellor) -- covered by the organisation, so nothing to pay. Needs organisations on
//   (ORGANIZATIONS_ENABLED=true); with them off no retainer covers anyone and that therapy is a card too.
// - guardpay_demo_org_owner: the organisation's owner.
// Every therapy and group but "Ask a Guardian" is marked as started while payments were simulated (payments_simulated_at), so paying for them
// is simulated whether or not PAYMENTS_SIMULATED is on locally -- and the two payments above are made with the switch on
// for this seeder only, as SimulatedPaymentsDemoSeeder does. No notification is sent while seeding.
// Local and CI only. Skipped once guardpay_demo_guardian exists, and when simulated payments aren't allowed here.
class GuardianPaysForWardDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const GUARDIAN = 'guardpay_demo_guardian';

    public const WARD = 'guardpay_demo_ward';

    public const COVERED_WARD = 'guardpay_demo_covered_ward';

    public const COUNSELLOR = 'guardpay_demo_counsellor';

    public const ORG_COUNSELLOR = 'guardpay_demo_org_counsellor';

    public const ORG_OWNER = 'guardpay_demo_org_owner';

    public const ORGANIZATION = 'Guardian Pays Demo Organisation';

    public const TO_PAY_THERAPY = 'Guardian Pays Demo -- 1:1 To Pay';

    public const ASK_THERAPY = 'Guardian Pays Demo -- Ask a Guardian';

    public const MEMBERS_ONLY_GROUP = 'Guardian Pays Demo -- Members-only Group';

    public const PER_SESSION_GROUP = 'Guardian Pays Demo -- Per-session Group';

    public const PER_SESSION_GROUP_SESSION = 'Guardian Pays Demo -- group session in three days';

    public const PAID_THERAPY = 'Guardian Pays Demo -- Paid By Guardian';

    public const REFUND_THERAPY = 'Guardian Pays Demo -- Refund Requested';

    public const COVERED_THERAPY = 'Guardian Pays Demo -- Organisation-covered Therapy';

    private bool $muted = false;

    public function run(): void
    {
        if ($this->refusedHere() || User::query()->where('username', self::GUARDIAN)->exists()) {
            return;
        }

        try {
            SimulatedPayments::assertAllowed((string) app()->environment(), true, config('services.paystack.secret_key'), config('services.paystack.public_key'));
        } catch (RuntimeException) {
            $this->command?->error('Not seeding the guardian-pays demo: simulated payments are only allowed when APP_ENV is '
                .implode(', ', SimulatedPayments::ALLOWED_ENVIRONMENTS).' and neither Paystack key is a live one.');

            return;
        }

        $this->whileSimulated(fn () => DB::transaction(fn () => $this->seed()));
    }

    // Runs $seed with payments simulated and organisations on, jobs run at once and notifications muted -- then puts all
    // of it back (SimulatedPaymentsDemoSeeder's way).
    private function whileSimulated(callable $seed): void
    {
        $keys = ['payments.simulated', 'organization.enabled', 'queue.default'];
        $before = array_combine($keys, array_map(fn (string $key) => config($key), $keys));

        // Left registered on purpose: it mutes nothing once $muted is false again.
        Event::listen(NotificationSending::class, fn () => $this->muted ? false : null);

        config(['payments.simulated' => true, 'organization.enabled' => true, 'queue.default' => 'sync']);
        $this->muted = true;

        try {
            $seed();
        } finally {
            $this->muted = false;
            config($before);
        }
    }

    private function seed(): void
    {
        $guardian = $this->person(self::GUARDIAN, 'Adwoa', 'GuardPay', 44);
        $ward = $this->person(self::WARD, 'Kojo', 'GuardPay', 15);
        $coveredWard = $this->person(self::COVERED_WARD, 'Efua', 'GuardPay', 14);
        foreach ([$ward, $coveredWard] as $minor) {
            Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
        }

        $counsellor = $this->counsellor(self::COUNSELLOR, 'Counsellor');

        // Still to pay.
        $this->therapy($ward, $counsellor, self::TO_PAY_THERAPY, 120);
        // Not simulated, so the ward sees "Ask a guardian to pay" on it (SCRUM-624 hides it on simulated places).
        $this->therapy($ward, $counsellor, self::ASK_THERAPY, 60, simulated: false);
        $this->group($ward, $counsellor, self::MEMBERS_ONLY_GROUP, 80, TherapyPerPaymentEnum::therapy);
        $perSession = $this->group($ward, $counsellor, self::PER_SESSION_GROUP, 40, TherapyPerPaymentEnum::session);
        $session = $counsellor->addedSessions()->make([
            'name' => self::PER_SESSION_GROUP_SESSION, 'about' => 'Seeded (SCRUM-623).',
            'start_time' => now()->addDays(3)->setTime(17, 0)->utc(), 'end_time' => now()->addDays(3)->setTime(18, 0)->utc(),
            'type' => SessionTypeEnum::online->value, 'status' => SessionStatusEnum::pending->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value,
        ]);
        $session->for()->associate($perSession);
        $session->save();

        // Paid by the guardian, through the same checks and checkout as the hub's Pay button.
        $this->guardianPays($guardian, $ward, $this->therapy($ward, $counsellor, self::PAID_THERAPY, 100));
        $refundable = $this->guardianPays($guardian, $ward, $this->therapy($ward, $counsellor, self::REFUND_THERAPY, 90));
        RequestRefundAction::new()->execute($guardian, $refundable, 'Seeded (SCRUM-623): a guardian asking for their payment back.');

        $this->coveredByOrganisation($coveredWard);
    }

    private function coveredByOrganisation(User $coveredWard): void
    {
        $owner = $this->person(self::ORG_OWNER, 'GuardPay', 'OrgOwner', 38);
        $organization = Organization::factory()->create([
            'name' => self::ORGANIZATION,
            'legal_name' => self::ORGANIZATION.' Ltd',
            'registration_number' => 'REG-GUARDPAY-001',
            'description' => 'Seeded organisation whose retainer covers a ward\'s therapy (SCRUM-623).',
            'email' => 'guardpay.demo.organisation@example.com',
            'is_provider' => true,
            'is_consumer' => true,
            'self_apply_enabled' => false,
            'verified_at' => now()->subMonths(3),
        ]);
        $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

        $counsellor = $this->counsellor(self::ORG_COUNSELLOR, 'OrgCounsellor');
        $affiliation = OrganizationCounsellor::query()->create([
            'organization_id' => $organization->id, 'counsellor_id' => $counsellor->id,
            'status' => OrganizationCounsellorStatusEnum::active->value, 'source' => 'INVITED',
        ]);
        $affiliation->compensations()->create([
            'set_by_id' => $owner->id,
            'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
            'amount' => 5000, // minor units: GHS 50.00
            'currency' => 'GHS',
            'effective_from' => now()->subMonths(3),
        ]);

        $membership = $organization->members()->create([
            'user_id' => $coveredWard->id, 'status' => OrganizationMemberStatusEnum::active->value, 'source' => 'INVITED',
        ]);
        $membership->billingConfigs()->create([
            // SCRUM-616: a retainer covers one-to-one therapy only.
            'mode' => OrganizationMemberBillingModeEnum::retainer->value, 'include_group_therapies' => false, 'effective_from' => now()->subMonths(3),
        ]);

        $this->therapy($coveredWard, $counsellor, self::COVERED_THERAPY, 150);
    }

    // The guardian's checkout for the ward's place (TransactionService::initiateCharge runs every check the Pay button's
    // request does), then "verified" by the simulated client -- which records the success, the earnings and access.
    private function guardianPays(User $guardian, User $ward, Therapy $therapy): Transaction
    {
        $started = app(TransactionService::class)->initiateCharge(TransactionDTO::new()->fromArray([
            'user' => $guardian, 'beneficiary' => $ward, 'for' => $therapy, 'callbackUrl' => route('transactions.callback'),
        ]));

        return VerifyPaystackTransactionAction::new()->execute(TransactionDTO::new()->fromArray([
            'user' => $guardian, 'reference' => $started['transaction']->reference,
        ]));
    }

    // A paid, in-session 1:1 therapy of a minor, started while payments were simulated (as CreateTherapyAction marks one:
    // by direct assignment -- the column is never fillable).
    private function therapy(User $client, Counsellor $counsellor, string $name, int $amount, bool $simulated = true): Therapy
    {
        $therapy = $client->addedTherapies()->create([
            'name' => $name, 'background_story' => 'Seeded for a guardian paying for their ward (SCRUM-623).',
            'counsellor_id' => $counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => false, 'public' => false, 'client_was_minor_at_creation' => true,
            'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => $amount, 'currency' => 'GHS', 'per' => TherapyPerPaymentEnum::therapy->value, 'strictPaymentGate' => true],
        ]);
        if ($simulated) {
            $therapy->payments_simulated_at = now();
            $therapy->save();
        }

        return $therapy;
    }

    // A private group the counsellor made (so a member's guardian can't open it -- SCRUM-610), with $member in it.
    private function group(User $member, Counsellor $counsellor, string $name, int $amount, TherapyPerPaymentEnum $per): GroupTherapy
    {
        $group = $counsellor->addedGroupTherapies()->make([
            'name' => $name, 'about' => 'Seeded group for a guardian paying for their ward (SCRUM-623).',
            'session_type' => $per === TherapyPerPaymentEnum::session ? TherapySessionTypeEnum::periodic->value : TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'max_users' => 10, 'allow_anyone' => false,
            'allow_in_person' => false, 'anonymous' => false, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => $amount, 'currency' => 'GHS', 'per' => $per->value, 'shareEqually' => true, 'strictPaymentGate' => true],
        ]);
        $group->payments_simulated_at = now();
        $group->save();
        $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
        $group->users()->attach($member->id, ['anonymous' => false, 'background_story' => 'Seeded member.', 'was_minor_at_join' => true]);

        return $group;
    }

    private function counsellor(string $username, string $last): Counsellor
    {
        $user = $this->person($username, 'GuardPay', $last, 41);
        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. GuardPay '.$last,
            'about' => 'Seeded counsellor for a guardian paying for their ward (SCRUM-623).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        // Verified and not ended (SCRUM-31).
        $counsellor->forceFill(['verified_at' => now()->subMonths(3), 'verification_expires_at' => now()->addMonths(9)])->save();

        return $counsellor;
    }

    private function person(string $username, string $first, string $last, int $age): User
    {
        return User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears($age)->subMonth()->toDateString(), 'country' => 'Ghana',
        ]);
    }
}
