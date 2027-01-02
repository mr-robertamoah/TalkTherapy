<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Actions\Guardianship\EnsureMinorHasActiveGuardianAction;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\DTOs\TransactionDTO;
use App\Exceptions\TransactionException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;

class EnsureCanPayForModelAction extends Action
{
    /** @var array<string, bool> */
    private array $guardianOfMinor = [];

    // Mirrors the ownership checks every other Therapy/GroupTherapy write path already uses
    // (EnsureCanUpdateTherapyAction, EnsureUserHasAccessToTherapyAction) rather than inventing a
    // new authorization rule: any signed-in user could otherwise generate a real Paystack
    // checkout link -- and see the price -- for a therapy/session belonging to someone else.
    //
    // SCRUM-620 (SCRUM-593 M2): the one gate for who may pay for whose place. The place is the beneficiary's
    // ($dto->beneficiary(), set only by the server -- TransactionController resolves a `wardId`); the payer is $dto->user.
    // Paying for someone else's place is a guardian paying for their minor ward (ensureMayPayForWard()); every check about
    // the place itself (a participant, not its counsellor, not paused) is asked of the beneficiary either way.
    public function execute(TransactionDTO $dto)
    {
        if (is_null($dto->user)) {
            throw new TransactionException('You must be signed in to make a payment.', 401);
        }

        $for = $dto->for instanceof Session ? $dto->for->for : $dto->for;

        if (! $for instanceof Therapy && ! $for instanceof GroupTherapy) {
            throw new TransactionException('You are not authorized to pay for this.', 403);
        }

        $beneficiary = $dto->beneficiary();
        $forSomeoneElse = ! $beneficiary->is($dto->user);

        if ($forSomeoneElse) {
            $this->ensureMayPayForWard($dto, $beneficiary);
        }

        // The counsellor is a participant too (isParticipant() is true for both sides), but paying for one's own service
        // makes no sense -- only the client side may be paid for. SCRUM-620: nor may a guardian pay for a place in a
        // therapy or group they are a counsellor on.
        if (! $for->isParticipant($beneficiary)
            || $this->isCounsellorOn($for, $beneficiary)
            || ($forSomeoneElse && $this->isCounsellorOn($for, $dto->user))) {
            throw new TransactionException('You are not authorized to pay for this.', 403);
        }

        // SCRUM-288: no new payment while the place's client is paused for a missing guardian (SCRUM-620: the ward's own
        // state, when a guardian pays -- a ward with a guardian that counts isn't paused, so this is the backstop).
        EnsureMinorHasActiveGuardianAction::new()->execute($beneficiary, $for, counterparty: false);

        // SCRUM-620 (security review): last, once the guardian is known to be entitled to this very place -- so the
        // "covered by your ward's organisation" answer is never given for a therapy the ward isn't in.
        if ($forSomeoneElse && $for instanceof Therapy
            && GetRetainerCoveringOrganizationAction::new()->execute($for, $beneficiary, $dto->for instanceof Session ? $dto->for : null)) {
            throw new TransactionException(__('payments.errors.ward_covered_by_organisation'), 422);
        }
    }

    // SCRUM-620 (the product owner's decisions on SCRUM-593): someone else's place may be paid for only by one of their
    // guardians that count while they are a minor (User::isActiveGuardianOfMinor -- SCRUM-288/609), as themselves: never
    // through an organisation (the ward's organisation is the ward's to choose, and SCRUM-595's organisation cap would be
    // sidestepped). Anyone else gets the generic refusal, so it never says whether a guardianship exists. (A one-to-one
    // therapy the ward's organisation's retainer covers -- unless the ward turned the cover down, SCRUM-616's own check --
    // is refused at the end of execute(), after the place checks.)
    private function ensureMayPayForWard(TransactionDTO $dto, User $ward): void
    {
        // SCRUM-622: kept per payer and ward on this instance -- only GetWardPayablesAction reuses one instance (across the
        // cards it checks in one request); a payment itself makes a new one, so it always reads afresh.
        if (! ($this->guardianOfMinor[$dto->user->id.':'.$ward->id] ??= $dto->user->isActiveGuardianOfMinor($ward))) {
            throw new TransactionException('You are not authorized to pay for this.', 403);
        }

        if (! is_null($dto->organizationId) || ! is_null($dto->organization)) {
            throw new TransactionException(__('payments.errors.ward_with_organisation'), 422);
        }

    }

    // Therapy::isCounsellor() calls $this->counsellor->is(...) with no null check of its own, so calling it on a Therapy
    // with no counsellor assigned yet would crash instead of cleanly returning false (GroupTherapy::isCounsellor() has no
    // such issue, since it queries a pivot rather than dereferencing a single relation).
    private function isCounsellorOn(Therapy|GroupTherapy $for, User $user): bool
    {
        return $user->counsellor
            && (! $for instanceof Therapy || $for->counsellor_id)
            && $for->isCounsellor($user->counsellor);
    }
}
