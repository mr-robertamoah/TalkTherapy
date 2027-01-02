<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\DTOs\GrantPaymentAccessDTO;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\OrganizationBillingSuspendedException;
use App\Exceptions\PaymentRequiredException;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationInvoiceLine;
use App\Models\PaymentAccessGrant;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;

// SCRUM-219/220 (TT-7.5a): the ONE shared payment-gate-satisfaction check -- extracted from
// EnsureUserHasAccessToTherapyAction (SCRUM-219, PER_THERAPY page-load case) so
// MessageService's session/topic/reply content checks (SCRUM-220) delegate to the identical
// logic rather than a second independent copy. Only ever meaningful for the therapy's own
// addedby (the paying client) -- callers must already have established that before calling this.
//
// TT-7.5b-b2/SCRUM-266: widened to GroupTherapy -- "only ever meaningful for the addedby" above
// no longer holds for GroupTherapy, where every paying MEMBER (not just whoever created the
// group) has their own independent payment standing; callers are responsible for having
// established that $user is a member (or counsellor, who this never gates -- see caller) before
// calling this, same division of responsibility as before.
class EnsureStrictPaymentGateSatisfiedAction extends Action
{
    // $session, when provided, is the specific Session the content being checked belongs to --
    // required to satisfy a PER_SESSION-payable gate (the grant/transaction lookup is scoped to
    // that Session, not the parent Therapy). Omit it for the PER_THERAPY-payable case.
    public function execute(Therapy|GroupTherapy $therapy, User $user, ?Session $session = null): void
    {
        // Before the retainer check, as always: a suspended organisation's member is blocked on a PER_SESSION therapy's
        // page load too (no session in view). A FREE session of a PER_SESSION therapy is never gated (SCRUM-597).
        if (! $this->isStrictlyPaid($therapy) || $this->isFreeSessionExempt($therapy, $session)) {
            return;
        }

        // TT-7.3b-f1/SCRUM-237: a retainer-covered engagement never produces a Transaction at
        // all (EnsureOrganizationCanPayForModelAction rejects the per-transaction charge attempt
        // outright), so without this bypass a retainer-covered client on a strict-gated therapy
        // could never satisfy the checks below -- a permanent lockout with no way to ever clear
        // it. Access is immediate and unconditional here, matching "retainer, regardless of
        // usage" -- this is deliberately NOT a patch to EnsureOrganizationCanPayForModelAction,
        // whose rejection of that charge attempt stays correct.
        $coveringOrganization = $this->getRetainerCoveringOrganization($therapy, $user, $session);

        if ($coveringOrganization) {
            // TT-7.3b-f2/SCRUM-238: layered on top of the unconditional bypass above, not a
            // replacement for it -- a suspended org's member must be BLOCKED here, never fall
            // through to the checks below, since a retainer-covered engagement has no personal
            // Transaction to satisfy them with (explicit product decision: no personal-pay
            // fallback -- responsibility stays with the org, not the member).
            if ($coveringOrganization->isBillingSuspended()) {
                throw new OrganizationBillingSuspendedException(
                    'Access is currently suspended because your organisation has an overdue retainer invoice. Please contact your organisation administrator.',
                    403
                );
            }

            return;
        }

        if (! $this->appliesTo($therapy, $session)) {
            return;
        }

        // PER_THERAPY: always the therapy itself, even with a session in context (SCRUM-220). PER_SESSION: that session.
        $this->ensureGrantedOrPaid($user, $this->isPerTherapy($therapy) ? $therapy : $session);
    }

    // SCRUM-597/598: whether the strict gate closes this content to someone with no payment standing for it -- a member
    // (execute() then looks for their payment) or someone outside a public therapy (never anyone's payment). See the
    // decision log (2026-12-31, SCRUM-598 + SCRUM-597).
    public function appliesTo(Therapy|GroupTherapy $therapy, ?Session $session = null): bool
    {
        if (! $this->isStrictlyPaid($therapy) || $this->isFreeSessionExempt($therapy, $session)) {
            return false;
        }

        return $this->isPerTherapy($therapy) || ($session !== null && $this->isPerSession($therapy));
    }

    // SCRUM-597: a FREE session of a PER_SESSION therapy can't be paid for, so it is never gated. Under PER_THERAPY one
    // payment covers every session and a session's FREE flag has no effect on the gate.
    public function isFreeSessionExempt(Therapy|GroupTherapy $therapy, ?Session $session): bool
    {
        return $session?->payment_type === TherapyPaymentTypeEnum::free->value && $this->isPerSession($therapy);
    }

    public function isStrictlyPaid(Therapy|GroupTherapy $therapy): bool
    {
        return $therapy->strictPaymentGate && $therapy->payment_type === TherapyPaymentTypeEnum::paid->value;
    }

    private function isPerTherapy(Therapy|GroupTherapy $therapy): bool
    {
        return data_get($therapy->payment_data, 'per') === TherapyPerPaymentEnum::therapy->value;
    }

    private function isPerSession(Therapy|GroupTherapy $therapy): bool
    {
        return data_get($therapy->payment_data, 'per') === TherapyPerPaymentEnum::session->value;
    }

    private function ensureGrantedOrPaid(User $user, Therapy|GroupTherapy|Session $payable): void
    {
        $hasGrant = PaymentAccessGrant::query()
            ->where('user_id', $user->id)
            ->where('for_type', $payable::class)
            ->where('for_id', $payable->id)
            ->exists();

        // SCRUM-616: a retainer invoice line for them on it is the organisation's payment for their place (a session held
        // before a client's opt-out; a group session billed under the rule before SCRUM-616) -- never asked to pay again.
        if ($hasGrant || OrganizationInvoiceLine::billedFor($user->id, $payable)) {
            return;
        }

        $successfulTransaction = $payable->transactions()
            ->where('user_id', $user->id)
            ->where('status', TransactionStatusEnum::success->value)
            ->latest('created_at')
            ->first();

        if ($successfulTransaction) {
            GrantPaymentAccessAction::new()->execute(GrantPaymentAccessDTO::new()->fromArray([
                'user' => $user,
                'for' => $payable,
                'transaction' => $successfulTransaction,
            ]));

            return;
        }

        throw new PaymentRequiredException('Payment is required to access this content.', 402);
    }

    // SCRUM-601 (review, performance): of $sessionIds, the ones $user has paid for or been granted -- what
    // ensureGrantedOrPaid() asks of one session, for many in two queries (a list's batch). Reads only: no grant is
    // written here (opening the session does that).
    /** @return array<int, int> */
    public function paidSessionIds(User $user, array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }

        $granted = PaymentAccessGrant::query()
            ->where('user_id', $user->id)
            ->where('for_type', Session::class)
            ->whereIn('for_id', $sessionIds)
            ->pluck('for_id');

        $paid = Transaction::query()
            ->where('user_id', $user->id)
            ->where('for_type', Session::class)
            ->whereIn('for_id', $sessionIds)
            ->where('status', TransactionStatusEnum::success->value)
            ->pluck('for_id');

        // SCRUM-616: and those on a retainer invoice for them (see ensureGrantedOrPaid()).
        $billed = OrganizationInvoiceLine::billedSessionIds($user->id, $sessionIds);

        return $granted->concat($paid)->concat($billed)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    // SCRUM-616 (review): of $sessions, those the client's organisation still covers because they started before the client
    // turned its cover down for $therapy (GetRetainerCoveringOrganizationAction::coveredDespiteDecline) -- open to them
    // unless that organisation's billing is suspended. What execute() answers for each, for a whole list at once.
    public function coveredBeforeDecline(Therapy|GroupTherapy $therapy, User $user, Collection $sessions): Collection
    {
        if (! $therapy instanceof Therapy || ! $therapy->organizationCoverDeclined()) {
            return collect();
        }

        $before = $sessions->filter(fn (Session $session) => GetRetainerCoveringOrganizationAction::coveredDespiteDecline($therapy, $session))->values();
        $organization = $before->isEmpty() ? null : $this->getRetainerCoveringOrganization($therapy, $user, $before->first());

        return $organization && ! $organization->isBillingSuspended() ? $before : collect();
    }

    // SCRUM-601 (review): the retainer part of execute() on its own -- null when no organisation's retainer covers
    // $user here, else whether that organisation's billing is suspended (which blocks rather than opens).
    public function retainerBlocks(Therapy|GroupTherapy $therapy, User $user): ?bool
    {
        $organization = $this->getRetainerCoveringOrganization($therapy, $user);

        return $organization ? $organization->isBillingSuspended() : null;
    }

    // Resolves the org covering $user's membership on a RETAINER basis for $therapy's
    // counsellor, when one exists -- i.e. this specific engagement is meant to be settled
    // through that org's periodic invoicing (TT-7.3b-e), never a per-transaction charge, so it
    // must never be blocked on one existing. Returns the Organization (not just a bool) so the
    // caller can also check its billing-suspension standing (TT-7.3b-f2).
    // SCRUM-616: never for a group (a retainer covers one-to-one therapy only), nor a therapy whose client turned it down --
    // but for a session of it that had started before they did ($session).
    private function getRetainerCoveringOrganization(Therapy|GroupTherapy $therapy, User $user, ?Session $session = null): ?Organization
    {
        return GetRetainerCoveringOrganizationAction::new()->execute($therapy, $user, $session);
    }
}
