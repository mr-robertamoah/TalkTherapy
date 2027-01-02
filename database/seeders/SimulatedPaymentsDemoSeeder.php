<?php

namespace Database\Seeders;

use App\Actions\Organization\InitiateOrganizationPaymentInstrumentRegistrationAction;
use App\Actions\Organization\Payout\TriggerOrganizationPayoutAction;
use App\Actions\Organization\PayoutAccount\ReviewOrganizationPayoutAccountAction;
use App\Actions\Organization\PayoutAccount\SetOrganizationPayoutAccountAction;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Organization\SettleOrganizationInvoiceAction;
use App\Actions\Payout\CreateCounsellorPayoutDestinationAction;
use App\Actions\Payout\TriggerCounsellorPayoutAction;
use App\Actions\Transaction\InitiatePaystackChargeAction;
use App\Actions\Transaction\RequestRefundAction;
use App\Actions\Transaction\VerifyPaystackTransactionAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\OrganizationPaymentInstrumentDTO;
use App\DTOs\OrganizationPayoutAccountDTO;
use App\DTOs\PayoutDestinationDTO;
use App\DTOs\ReviewOrganizationPayoutAccountDTO;
use App\DTOs\TransactionDTO;
use App\DTOs\TriggerPayoutDTO;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\PayoutDestinationTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationPayoutAccount;
use App\Models\Profession;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\SimulatedPayments;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

// SCRUM-570 (SCRUM-561 M8, TT-7.12): a ready world for testers of the "payments off" switch (PAYMENTS_SIMULATED).
// Passwords: "password". Every money row here is is_simulated = true, made by the app's own actions with the switch
// turned on for this seeder alone (config, in this process only -- put back afterwards), so the rows are exactly what
// the simulated flows make: `sim_` references, "Simulated account" recipients, "Simulated" cards, "Simulated: not sent"
// payouts. The switch on the server itself can be on or off. Nothing reaches Paystack, and no notification is sent
// while seeding (each flow's emails are for testers to trigger).
//
// - simpay_demo_client, with simpay_demo_counsellor:
//   - "Simulated Payments Demo -- Paid Therapy": GHS 150, paid (simulated), already started -- access granted.
//   - "Simulated Payments Demo -- To Pay": GHS 120, not paid yet -- the free checkout to walk through.
//   - "Simulated Payments Demo -- Refund Requested": GHS 100, paid (simulated), a refund request pending admin review.
//   - "Simulated Payments Demo -- Earlier Therapy": GHS 150, paid two weeks ago and already paid out.
//   All four were started while simulated (payments_simulated_at), so they stay free after the switch goes off.
// - simpay_demo_counsellor: a simulated payout destination (usable at once), a simulated payout two weeks ago
//   ("Simulated: not sent"), and GHS 225.00 of simulated earnings pending -- Withdraw works straight away.
// - "Simulated Payments Demo Organisation" (verified provider and consumer), owner simpay_demo_org_owner:
//   - a simulated payout account, approved three weeks ago (usable at once), and a simulated card;
//   - counsellor simpay_demo_org_counsellor (ACTIVE, GHS 50.00 fixed terms with a 20% revenue share);
//   - simpay_demo_org_client pays the counsellor personally (PER_SESSION, GHS 200): four sessions paid, the first two
//     two weeks ago (their GHS 72.00 of shares paid out by a simulated organisation payout), the last two now -- GHS
//     72.00 of simulated revenue share ready to pay out;
//   - simpay_demo_org_member is on the retainer: last month's simulated invoice is settled ("nothing to pay"), and this
//     month's is open.
// Local and CI only: the testing server is never demo-seeded (the user, 2026-12-30 -- only an administrator there).
// Skipped once simpay_demo_client exists. Needs a platform administrator to approve the payout account (the first
// super administrator that isn't suspended -- DatabaseSeeder's), and simulated payments allowed here (SimulatedPayments: APP_ENV local, testing or staging, no
// live Paystack key) -- otherwise it says why and seeds nothing.
class SimulatedPaymentsDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const CLIENT = 'simpay_demo_client';

    public const COUNSELLOR = 'simpay_demo_counsellor';

    public const ORG_OWNER = 'simpay_demo_org_owner';

    public const ORG_COUNSELLOR = 'simpay_demo_org_counsellor';

    public const ORG_CLIENT = 'simpay_demo_org_client';

    public const ORG_MEMBER = 'simpay_demo_org_member';

    public const ORGANIZATION = 'Simulated Payments Demo Organisation';

    public const PAID_THERAPY = 'Simulated Payments Demo -- Paid Therapy';

    public const TO_PAY_THERAPY = 'Simulated Payments Demo -- To Pay';

    public const REFUND_THERAPY = 'Simulated Payments Demo -- Refund Requested';

    public const EARLIER_THERAPY = 'Simulated Payments Demo -- Earlier Therapy';

    private bool $muted = false;

    private User $reviewer;

    public function run(): void
    {
        if ($this->refusedHere() || User::query()->where('username', self::CLIENT)->exists()) {
            return;
        }

        if ($problem = $this->simulationProblem()) {
            $this->command?->error('Not seeding the simulated payments demo: '.$problem);

            return;
        }

        $reviewer = User::query()->whereSuperAdmin()->whereNotAccountSuspended()->orderBy('id')->first()
            ?? User::query()->whereAdmin()->orderBy('id')->first();

        if (! $reviewer) {
            $this->command?->error('Not seeding the simulated payments demo: it needs a platform administrator to approve the organisation\'s payout account (run DatabaseSeeder).');

            return;
        }

        $this->reviewer = $reviewer;
        $this->whileSimulated(fn () => DB::transaction(fn () => $this->seed()));
    }

    // Why simulated payments may not be on here (SimulatedPayments' own allow-list), or null.
    private function simulationProblem(): ?string
    {
        try {
            SimulatedPayments::assertAllowed((string) app()->environment(), true, config('services.paystack.secret_key'), config('services.paystack.public_key'));
        } catch (RuntimeException) {
            return 'simulated payments are only allowed when APP_ENV is '.implode(', ', SimulatedPayments::ALLOWED_ENVIRONMENTS)
                .' and neither Paystack key is a live one.';
        }

        return null;
    }

    // Runs $seed with the switch on, organisation revenue share on, jobs run at once (so each payout and settlement
    // finishes inside the seeder, not later on a worker) and notifications muted -- then puts all of it back.
    private function whileSimulated(callable $seed): void
    {
        // SCRUM-600: organisations on too (the revenue share is a sub-flag of them).
        $keys = ['payments.simulated', 'organization.enabled', 'payments.organization_revenue_share.enabled', 'queue.default'];
        $before = array_combine($keys, array_map(fn (string $key) => config($key), $keys));
        $now = Carbon::getTestNow();

        // Left registered after the seeder on purpose: it mutes nothing once $muted is false again (the finally below).
        Event::listen(NotificationSending::class, fn () => $this->muted ? false : null);

        config(['payments.simulated' => true, 'organization.enabled' => true, 'payments.organization_revenue_share.enabled' => true, 'queue.default' => 'sync']);
        $this->muted = true;

        try {
            if (! SimulatedPayments::isOn()) {
                throw new RuntimeException('Simulated payments could not be turned on for the demo seeder.');
            }

            $seed();
        } finally {
            $this->muted = false;
            config($before);
            Carbon::setTestNow($now);
        }
    }

    private function seed(): void
    {
        $this->clientAndCounsellor();
        $this->organisation();
    }

    private function clientAndCounsellor(): void
    {
        $client = $this->person(self::CLIENT, 'Client');
        $counsellor = $this->counsellor(self::COUNSELLOR, 'Counsellor');

        $this->payoutDestination($counsellor);

        // Two weeks ago: a payment, then a payout of it.
        $this->at(now()->subWeeks(2)->subDay(), fn () => $this->pay($client, $this->therapy($client, $counsellor, self::EARLIER_THERAPY, 150)));
        $this->at(now()->subWeeks(2), fn () => TriggerCounsellorPayoutAction::new()->execute(TriggerPayoutDTO::new()->fromArray(['user' => $counsellor->user])));

        // Now: an already-started paid therapy, one to pay, and a paid one the client wants refunded.
        $this->pay($client, $this->therapy($client, $counsellor, self::PAID_THERAPY, 150));
        $this->therapy($client, $counsellor, self::TO_PAY_THERAPY, 120);
        $refundable = $this->pay($client, $this->therapy($client, $counsellor, self::REFUND_THERAPY, 100));

        RequestRefundAction::new()->execute($client, $refundable, 'Seeded (SCRUM-570): to try a simulated refund.');
    }

    private function payoutDestination(Counsellor $counsellor): void
    {
        CreateCounsellorPayoutDestinationAction::new()->execute(PayoutDestinationDTO::new()->fromArray([
            'user' => $counsellor->user, 'type' => PayoutDestinationTypeEnum::nuban, 'accountNumber' => '0000000001',
            'bankCode' => '030100', 'currency' => 'GHS',
        ]));
    }

    private function organisation(): void
    {
        $owner = $this->person(self::ORG_OWNER, 'Owner');
        $organization = Organization::factory()->create([
            'name' => self::ORGANIZATION,
            'legal_name' => self::ORGANIZATION.' Ltd',
            'registration_number' => 'REG-SIMPAY-001',
            'description' => 'Seeded organisation for simulated payments (SCRUM-570).',
            'email' => 'simpay.demo.organisation@example.com',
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
            'amount' => 5000, // SCRUM-607: minor units (pesewas), like every other amount -- GHS 50.00
            'currency' => 'GHS',
            'revenue_share_bps' => 2000,
            'effective_from' => now()->subMonths(3),
        ]);

        // Three weeks ago: the payout account, set by the owner and approved by a platform administrator.
        $this->at(now()->subWeeks(3), fn () => $this->payoutAccount($organization, $owner));

        // Revenue share: four sessions paid personally; the first two paid out two weeks ago.
        $orgClient = $this->person(self::ORG_CLIENT, 'OrgClient');
        $therapy = $this->therapy($orgClient, $counsellor, 'Simulated Payments Demo -- Organisation Counsellor', 200, TherapyPerPaymentEnum::session);
        $this->at(now()->subWeeks(2)->subDays(2), function () use ($orgClient, $therapy) {
            $this->pay($orgClient, $this->session($therapy, SessionStatusEnum::held));
            $this->pay($orgClient, $this->session($therapy, SessionStatusEnum::held));
        });
        $this->at(now()->subWeeks(2), fn () => TriggerOrganizationPayoutAction::new()->execute(OrganizationDTO::new()->fromArray(['user' => $owner, 'organization' => $organization])));
        $this->pay($orgClient, $this->session($therapy, SessionStatusEnum::held));
        $this->pay($orgClient, $this->session($therapy, SessionStatusEnum::pending));

        // The card, registered now (no checkout: the simulated client "verifies" it at once).
        $registration = InitiateOrganizationPaymentInstrumentRegistrationAction::new()->execute(OrganizationPaymentInstrumentDTO::new()->fromArray([
            'user' => $owner, 'organization' => $organization, 'currency' => 'GHS', 'callbackUrl' => route('organizations.payment_instrument', ['organizationId' => $organization->id]),
        ]));
        $this->verify($owner, $registration['transaction']);

        // The retainer: a session held last month (its invoice settled now that the month has closed) and one this month.
        $member = $this->person(self::ORG_MEMBER, 'OrgMember');
        $membership = $organization->members()->create([
            'user_id' => $member->id, 'status' => OrganizationMemberStatusEnum::active->value, 'source' => 'INVITED',
        ]);
        $membership->billingConfigs()->create([
            // SCRUM-616: a retainer covers one-to-one therapy only.
            'mode' => OrganizationMemberBillingModeEnum::retainer->value, 'include_group_therapies' => false, 'effective_from' => now()->subMonths(3),
        ]);
        $retainerTherapy = $this->therapy($member, $counsellor, 'Simulated Payments Demo -- Retainer Therapy', 200, TherapyPerPaymentEnum::session);

        $this->at(now()->subMonthNoOverflow()->startOfMonth()->addDays(14)->setTime(10, 0), fn () => RecordOrganizationInvoiceLineForSessionAction::new()->execute($this->session($retainerTherapy, SessionStatusEnum::held)));
        SettleOrganizationInvoiceAction::new()->execute(OrganizationInvoice::query()->where('organization_id', $organization->id)->whereSimulated()->sole());
        RecordOrganizationInvoiceLineForSessionAction::new()->execute($this->session($retainerTherapy, SessionStatusEnum::held));
    }

    private function payoutAccount(Organization $organization, User $owner): void
    {
        $account = SetOrganizationPayoutAccountAction::new()->execute(OrganizationPayoutAccountDTO::new()->fromArray([
            'user' => $owner, 'organization' => $organization, 'type' => PayoutDestinationTypeEnum::nuban,
            'accountNumber' => '0000000002', 'bankCode' => '030100', 'currency' => 'GHS',
        ]));

        ReviewOrganizationPayoutAccountAction::new()->execute(ReviewOrganizationPayoutAccountDTO::new()->fromArray([
            'user' => $this->reviewer, 'account' => OrganizationPayoutAccount::query()->findOrFail($account->id), 'approve' => true, 'revision' => $account->revision,
        ]));
    }

    // A client's checkout, as the payment button and the callback run it: started, then "verified" by the simulated
    // client -- which records the success, the earnings (and any revenue share) and access.
    private function pay(User $payer, Therapy|Session $for): Transaction
    {
        $started = InitiatePaystackChargeAction::new()->execute(TransactionDTO::new()->fromArray([
            'user' => $payer, 'for' => $for, 'callbackUrl' => route('transactions.callback'),
        ]));

        return $this->verify($payer, $started['transaction']);
    }

    private function verify(User $payer, Transaction $transaction): Transaction
    {
        return VerifyPaystackTransactionAction::new()->execute(TransactionDTO::new()->fromArray([
            'user' => $payer, 'reference' => $transaction->reference,
        ]));
    }

    // Runs $callback as if it were $at (created_at, approval and payout times), then comes back to now.
    private function at(CarbonInterface $at, callable $callback): void
    {
        $now = Carbon::getTestNow();
        Carbon::setTestNow($at);

        try {
            $callback();
        } finally {
            Carbon::setTestNow($now);
        }
    }

    // A paid, in-session therapy started while payments were simulated (as CreateTherapyAction marks one: by direct
    // assignment -- the column is never fillable).
    private function therapy(User $client, Counsellor $counsellor, string $name, int $amount, TherapyPerPaymentEnum $per = TherapyPerPaymentEnum::therapy): Therapy
    {
        $therapy = $client->addedTherapies()->create([
            'name' => $name, 'background_story' => 'Seeded for simulated payments (SCRUM-570).',
            'counsellor_id' => $counsellor->id,
            'session_type' => $per === TherapyPerPaymentEnum::session ? TherapySessionTypeEnum::periodic->value : TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => false, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => $amount, 'currency' => 'GHS', 'per' => $per->value, 'strictPaymentGate' => true],
        ]);
        $therapy->payments_simulated_at = now();
        $therapy->save();

        return $therapy;
    }

    // A paid online session: held two hours ago, or still to come in three days.
    private function session(Therapy $therapy, SessionStatusEnum $status): Session
    {
        $start = $status === SessionStatusEnum::held ? now()->subHours(2) : now()->addDays(3);
        $session = $therapy->counsellor->addedSessions()->make([
            'name' => 'Simulated Payments Demo Session', 'about' => 'Seeded (SCRUM-570).',
            'start_time' => $start, 'end_time' => $start->copy()->addHour(),
            'type' => SessionTypeEnum::online->value, 'status' => $status->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value,
        ]);
        $session->for()->associate($therapy);
        $session->save();

        return $session;
    }

    private function counsellor(string $username, string $last): Counsellor
    {
        $user = $this->person($username, $last);
        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. SimPay '.$last,
            'about' => 'Seeded counsellor for simulated payments (SCRUM-570).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subMonths(3), 'verification_expires_at' => now()->addMonths(9)])->save();

        return $counsellor;
    }

    private function person(string $username, string $last): User
    {
        return User::factory()->create([
            'firstName' => 'SimPay', 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(34)->toDateString(), 'country' => 'Ghana',
        ]);
    }
}
