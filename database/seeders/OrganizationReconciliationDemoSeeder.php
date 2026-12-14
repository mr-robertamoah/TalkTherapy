<?php

namespace Database\Seeders;

use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\Actions\Transaction\ResolveTransactionSubjectAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\Profession;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\OrganizationReconciliationMemberLabel;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// SCRUM-533: the organisation reconciliation page's filters, refunds column, totals, CSV and invoice PDF, with
// something in every state. Passwords: "password". "Reconciliation Demo Collective":
// - org_recon_demo_owner (owner) and org_recon_demo_admin (admin): both see /organizations/{id}/reconciliation and export.
// - org_recon_demo_member: a plain member -- refused the page, the CSV and the PDF.
// - org_recon_demo_other_owner: owner of "Reconciliation Demo Other Org" -- refused this organisation's.
// - Counsellors Dr. Recon Ama and Dr. Recon Kofi (org_recon_demo_counsellor_ama / _kofi).
// - 12 pay-per-use charges over five months (two pages): paid, pending, failed, abandoned, one in USD (a second currency
//   in the totals); a refund whose counsellor share was reversed, one needing manual follow-up (already paid out), one in
//   progress.
// - Retainer invoices: two settled (one with a refund and reversed shares) with PDFs, one failed, one open.
// Every therapy and session carries a private name (THERAPY_NAME, SESSION_NAME) that must never appear on the page, in
// a CSV or in a PDF.
// SCRUM-535 (P7): org_recon_demo_member_two lets the Collective see their name -- their rows say "Recon Member2" -- and
// has one more paid charge, for an ANONYMOUS therapy (ANONYMOUS_THERAPY_NAME), which still says "Member". The other
// members haven't consented: "Member".
// Safe to run again: skipped once org_recon_demo_owner exists, except the SCRUM-535 part, added if it is missing.
class OrganizationReconciliationDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const ORGANIZATION_NAME = 'Reconciliation Demo Collective';

    public const THERAPY_NAME = 'Reconciliation Demo -- private therapy name (never on the reconciliation page)';

    public const SESSION_NAME = 'Reconciliation Demo -- private session name (never on the reconciliation page)';

    public const ANONYMOUS_THERAPY_NAME = 'Reconciliation Demo -- private anonymous therapy name (never on the reconciliation page)';

    private int $references = 0;

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        if (! User::query()->where('username', 'org_recon_demo_owner')->exists()) {
            $this->collective();
        }

        DB::transaction(fn () => $this->namingConsent());
    }

    private function collective(): void
    {
        DB::transaction(function () {
            $owner = $this->person('org_recon_demo_owner', 'Recon', 'Owner');
            $admin = $this->person('org_recon_demo_admin', 'Recon', 'Admin');
            $organization = $this->organization(self::ORGANIZATION_NAME, $owner);
            $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

            $this->organization('Reconciliation Demo Other Org', $this->person('org_recon_demo_other_owner', 'Recon', 'OtherOwner'));

            $members = collect(['org_recon_demo_member', 'org_recon_demo_member_two', 'org_recon_demo_member_three'])
                ->map(function (string $username, int $index) use ($organization) {
                    $member = $this->person($username, 'Recon', 'Member'.($index + 1));
                    $organization->members()->create(['user_id' => $member->id, 'status' => OrganizationMemberStatusEnum::active->value, 'source' => 'INVITED']);

                    return $member;
                });

            $ama = $this->counsellor('org_recon_demo_counsellor_ama', 'Ama');
            $kofi = $this->counsellor('org_recon_demo_counsellor_kofi', 'Kofi');

            $this->charges($organization, $owner, $members->all(), $ama, $kofi);
            $this->invoices($organization, $owner, $members->all(), $ama, $kofi);
        });
    }

    // SCRUM-535: org_recon_demo_member_two consents to the Collective naming them, and has a paid charge for an anonymous
    // therapy (never named). Added to an existing demo too.
    private function namingConsent(): void
    {
        $organization = Organization::query()->where('name', self::ORGANIZATION_NAME)->first();
        $member = User::query()->where('username', 'org_recon_demo_member_two')->first();
        $kofi = Counsellor::query()->where('name', 'Dr. Recon Kofi')->first();
        $membership = $organization && $member ? $organization->members()->where('user_id', $member->id)->first() : null;

        if (! $membership || ! $kofi) {
            return;
        }

        if (! $membership->sharesNameWithOrganization()) {
            $membership->forceFill(['name_shared_with_org_at' => now()])->save();
        }

        if (! Therapy::query()->where('name', self::ANONYMOUS_THERAPY_NAME)->exists()) {
            $therapy = $this->therapy($member, $kofi, anonymous: true);
            $charge = $this->charge($organization, $member, $therapy, 7500, 'GHS', TransactionStatusEnum::success, now()->subDays(4));
            $this->earning($charge, $kofi, 6750, CounsellorEarningStatusEnum::pending);
        }

        // A demo seeded before the member_anonymous snapshot (whose rows default to anonymous): set it on the
        // Collective's member rows as the charge and invoice actions would have.
        $this->snapshotAnonymity($organization);
    }

    private function snapshotAnonymity(Organization $organization): void
    {
        $charges = Transaction::query()->with('user')->where('organization_id', $organization->id)
            ->where('for_type', '!=', OrganizationInvoice::class)->where('member_anonymous', true)->get();
        LoadTransactionSubjectsAction::new()->execute($charges);
        foreach ($charges as $charge) {
            if ($charge->user && ! OrganizationReconciliationMemberLabel::isAnonymousIn(ResolveTransactionSubjectAction::new()->forTransaction($charge), $charge->user)) {
                $charge->forceFill(['member_anonymous' => false])->saveQuietly();
            }
        }

        $lines = OrganizationInvoiceLine::query()->with(['session.for', 'user'])->where('member_anonymous', true)
            ->whereIn('organization_invoice_id', OrganizationInvoice::query()->where('organization_id', $organization->id)->select('id'))->get();
        foreach ($lines as $line) {
            if ($line->user && ! OrganizationReconciliationMemberLabel::isAnonymousIn($line->session?->for, $line->user)) {
                $line->forceFill(['member_anonymous' => false])->saveQuietly();
            }
        }
    }

    private function charges(Organization $organization, User $owner, array $members, Counsellor $ama, Counsellor $kofi): void
    {
        [$first, $second, $third] = $members;
        $paidOut = fn (Counsellor $counsellor, int $amount) => CounsellorPayout::query()->create([
            'counsellor_id' => $counsellor->id, 'initiated_by_id' => $owner->id, 'reference' => $this->reference('payout'),
            'amount' => $amount, 'currency' => 'GHS', 'status' => CounsellorPayoutStatusEnum::succeeded->value,
        ]);

        // Paid, the counsellor already paid out.
        $charge = $this->charge($organization, $first, $this->therapy($first, $ama), 15000, 'GHS', TransactionStatusEnum::success, now()->subMonths(5));
        $this->earning($charge, $ama, 13500, CounsellorEarningStatusEnum::paidOut, $paidOut($ama, 13500));

        $this->charge($organization, $second, $this->therapy($second, $kofi), 6000, 'GHS', TransactionStatusEnum::abandoned, now()->subMonths(4));

        $charge = $this->charge($organization, $third, $this->therapy($third, $kofi), 10000, 'GHS', TransactionStatusEnum::success, now()->subMonths(4)->addWeek());
        $this->earning($charge, $kofi, 9000, CounsellorEarningStatusEnum::pending);

        // Refunded before any payout: ReconcileOrgFinancedRefundAction reversed the counsellor's share.
        $charge = $this->charge($organization, $second, $this->therapy($second, $kofi), 12000, 'GHS', TransactionStatusEnum::success, now()->subMonths(3));
        $this->earning($charge, $kofi, 10800, CounsellorEarningStatusEnum::reversed);
        $this->refund($charge, RefundStatusEnum::success, now()->subMonths(3)->addDays(5));

        // Refunded after the counsellor was paid: needs manual follow-up.
        $charge = $this->charge($organization, $first, $this->therapy($first, $ama), 9000, 'GHS', TransactionStatusEnum::success, now()->subMonths(2));
        $this->earning($charge, $ama, 8100, CounsellorEarningStatusEnum::paidOut, $paidOut($ama, 8100));
        $this->refund($charge, RefundStatusEnum::success, now()->subMonths(2)->addDays(10));

        // A session of a per-session therapy.
        $charge = $this->charge($organization, $third, $this->session($this->therapy($third, $ama), now()->subWeeks(7)), 5000, 'GHS', TransactionStatusEnum::success, now()->subWeeks(7));
        $this->earning($charge, $ama, 4500, CounsellorEarningStatusEnum::pending);

        // A refund still in progress.
        $charge = $this->charge($organization, $first, $this->therapy($first, $ama), 7000, 'GHS', TransactionStatusEnum::success, now()->subWeeks(5));
        $this->earning($charge, $ama, 6300, CounsellorEarningStatusEnum::pending);
        $this->refund($charge, RefundStatusEnum::processing, now()->subWeeks(4));

        $this->charge($organization, $second, $this->therapy($second, $kofi), 8000, 'GHS', TransactionStatusEnum::failed, now()->subWeeks(3));

        $charge = $this->charge($organization, $third, $this->therapy($third, $ama), 11000, 'GHS', TransactionStatusEnum::success, now()->subWeeks(2));
        $this->earning($charge, $ama, 9900, CounsellorEarningStatusEnum::pending);

        // A second currency.
        $charge = $this->charge($organization, $second, $this->therapy($second, $kofi, 'USD'), 5000, 'USD', TransactionStatusEnum::success, now()->subDays(10));
        $this->earning($charge, $kofi, 4500, CounsellorEarningStatusEnum::pending, null, 'USD');

        $charge = $this->charge($organization, $first, $this->therapy($first, $kofi), 9500, 'GHS', TransactionStatusEnum::success, now()->subDays(6));
        $this->earning($charge, $kofi, 8550, CounsellorEarningStatusEnum::pending);

        $this->charge($organization, $third, $this->therapy($third, $ama), 8000, 'GHS', TransactionStatusEnum::pending, now()->subDays(2));
    }

    private function invoices(Organization $organization, User $owner, array $members, Counsellor $ama, Counsellor $kofi): void
    {
        [$first, $second, $third] = $members;
        $retainer = $this->therapy($first, $ama, 'GHS', 'PER_SESSION');
        $retainerKofi = $this->therapy($second, $kofi, 'GHS', 'PER_SESSION');
        $retainerThird = $this->therapy($third, $ama, 'GHS', 'PER_SESSION');

        // Three months ago: the charge failed (billing was later restored, so the organisation isn't suspended).
        $this->invoice($organization, $owner, 3, OrganizationInvoiceStatusEnum::failed, [
            [$retainer, $first, $ama, 4000, 400],
        ]);

        // Two months ago: settled, three members, both counsellors.
        $this->invoice($organization, $owner, 2, OrganizationInvoiceStatusEnum::settled, [
            [$retainer, $first, $ama, 4000, 400],
            [$retainerKofi, $second, $kofi, 4500, 450],
            [$retainerThird, $third, $ama, 4000, 400],
        ]);

        // Last month: settled, then refunded -- the counsellors' (still pending) shares were reversed.
        $settlement = $this->invoice($organization, $owner, 1, OrganizationInvoiceStatusEnum::settled, [
            [$retainer, $first, $ama, 4000, 400],
            [$retainerKofi, $second, $kofi, 4500, 450],
        ], CounsellorEarningStatusEnum::reversed);
        $this->refund($settlement, RefundStatusEnum::success, now()->startOfMonth()->addDays(3));

        // This month: still open.
        $this->invoice($organization, $owner, 0, OrganizationInvoiceStatusEnum::open, [
            [$retainer, $first, $ama, 4000, 400],
        ]);
    }

    // One retainer period, $monthsAgo months back, with a line per [therapy, member, counsellor, net, fee]; a settled
    // one gets its settlement charge and the counsellors' earnings, returned.
    private function invoice(Organization $organization, User $owner, int $monthsAgo, OrganizationInvoiceStatusEnum $status, array $lines, CounsellorEarningStatusEnum $earningStatus = CounsellorEarningStatusEnum::pending): ?Transaction
    {
        $start = now()->subMonthsNoOverflow($monthsAgo)->startOfMonth();
        $total = array_sum(array_map(fn (array $line) => $line[3] + $line[4], $lines));

        $invoice = OrganizationInvoice::query()->create([
            'organization_id' => $organization->id, 'currency' => 'GHS',
            'period_start' => $start->toDateString(), 'period_end' => $start->copy()->endOfMonth()->toDateString(),
            'status' => $status->value,
            'amount' => $status === OrganizationInvoiceStatusEnum::settled ? $total : null,
        ]);

        $created = [];
        foreach ($lines as $index => [$therapy, $member, $counsellor, $net, $fee]) {
            $created[] = OrganizationInvoiceLine::query()->create([
                'organization_invoice_id' => $invoice->id,
                'session_id' => $this->session($therapy, $start->copy()->addDays(3 + 4 * $index)->setTime(10, 0))->id,
                'user_id' => $member->id, 'counsellor_id' => $counsellor->id,
                'net_amount' => $net, 'fee_amount' => $fee, 'currency' => 'GHS',
                // SCRUM-535: as RecordOrganizationInvoiceLineForSessionAction snapshots it.
                'member_anonymous' => OrganizationReconciliationMemberLabel::isAnonymousIn($therapy, $member),
            ]);
        }

        if ($status !== OrganizationInvoiceStatusEnum::settled) {
            return null;
        }

        $settlement = $this->charge($organization, $owner, $invoice, $total, 'GHS', TransactionStatusEnum::success, $start->copy()->endOfMonth()->addDay()->setTime(6, 0));

        foreach ($created as $line) {
            CounsellorEarning::query()->create([
                'transaction_id' => $settlement->id, 'counsellor_id' => $line->counsellor_id, 'organization_invoice_line_id' => $line->id,
                'gross_amount' => $line->net_amount + $line->fee_amount, 'net_amount' => $line->net_amount, 'fee_amount' => $line->fee_amount,
                'currency' => 'GHS', 'status' => $earningStatus->value,
            ]);
        }

        return $settlement;
    }

    private function charge(Organization $organization, User $member, Therapy|Session|OrganizationInvoice $for, int $amount, string $currency, TransactionStatusEnum $status, CarbonInterface $at): Transaction
    {
        $transaction = Transaction::query()->create([
            'for_type' => $for::class, 'for_id' => $for->id, 'user_id' => $member->id, 'organization_id' => $organization->id,
            'reference' => $for instanceof OrganizationInvoice ? $this->reference('settlement') : ChargeOrganizationForModelAction::REFERENCE_PREFIX.Str::uuid(),
            // SCRUM-535: as ChargeOrganizationForModelAction snapshots it.
            'member_anonymous' => OrganizationReconciliationMemberLabel::isAnonymousIn(ResolveTransactionSubjectAction::new()->execute($for instanceof OrganizationInvoice ? null : $for), $member),
            'amount' => $amount, 'currency' => $currency, 'status' => $status->value,
        ]);
        $transaction->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        return $transaction;
    }

    private function earning(Transaction $charge, Counsellor $counsellor, int $net, CounsellorEarningStatusEnum $status, ?CounsellorPayout $payout = null, string $currency = 'GHS'): void
    {
        CounsellorEarning::query()->create([
            'transaction_id' => $charge->id, 'counsellor_id' => $counsellor->id, 'counsellor_payout_id' => $payout?->id,
            'gross_amount' => $charge->amount, 'net_amount' => $net, 'fee_amount' => $charge->amount - $net,
            'currency' => $currency, 'status' => $status->value,
        ]);
    }

    private function refund(Transaction $transaction, RefundStatusEnum $status, CarbonInterface $at): void
    {
        $refund = Refund::query()->create([
            'transaction_id' => $transaction->id, 'requested_by_id' => $transaction->user_id,
            'reference' => $this->reference('refund'), 'amount' => $transaction->amount, 'currency' => $transaction->currency,
            'reason' => 'Seeded (SCRUM-533) -- a refund reason is never shown to the organisation.',
            'status' => $status->value,
        ]);
        $refund->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
    }

    private function organization(string $name, User $owner): Organization
    {
        $organization = Organization::factory()->create([
            'name' => $name, 'is_consumer' => true, 'is_provider' => false, 'verified_at' => now(),
            'description' => 'Seeded for the reconciliation filters, refunds, totals and exports (SCRUM-533).',
        ]);
        $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

        return $organization;
    }

    private function person(string $username, string $first, string $last): User
    {
        return User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(35)->toDateString(),
        ]);
    }

    private function counsellor(string $username, string $name): Counsellor
    {
        $user = $this->person($username, 'Recon', $name);

        $counsellor = $user->counsellor()->create([
            'name' => "Dr. Recon {$name}",
            'about' => 'Seeded counsellor for the reconciliation demo (SCRUM-533).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subYear(), 'verification_expires_at' => now()->addYear()])->save();

        return $counsellor;
    }

    private function therapy(User $member, Counsellor $counsellor, string $currency = 'GHS', string $per = 'PER_THERAPY', bool $anonymous = false): Therapy
    {
        return $member->addedTherapies()->create([
            'name' => $anonymous ? self::ANONYMOUS_THERAPY_NAME : self::THERAPY_NAME, 'background_story' => 'Seeded for the reconciliation demo (SCRUM-533).',
            'counsellor_id' => $counsellor->id, 'session_type' => TherapySessionTypeEnum::once->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value, 'allow_in_person' => false,
            'anonymous' => $anonymous, 'public' => false, 'status' => TherapyStatusEnum::in_session->value,
            'payment_data' => ['amount' => 100, 'currency' => $currency, 'per' => $per],
        ]);
    }

    private function session(Therapy $therapy, CarbonInterface $at): Session
    {
        $session = $therapy->counsellor->addedSessions()->make([
            'name' => self::SESSION_NAME, 'about' => 'Seeded (SCRUM-533).',
            'start_time' => $at, 'end_time' => $at->copy()->addHour(),
            'type' => SessionTypeEnum::online->value, 'status' => SessionStatusEnum::held->value,
            'payment_type' => TherapyPaymentTypeEnum::paid->value,
        ]);
        $session->for()->associate($therapy);
        $session->save();

        return $session;
    }

    private function reference(string $kind): string
    {
        return 'org_recon_demo_'.$kind.'_'.(++$this->references).'_'.Str::lower(Str::random(8));
    }
}
