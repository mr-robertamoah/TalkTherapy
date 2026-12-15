<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;

// TT-7.3b-c/SCRUM-234 (reviewer finding): the ONE place "a Session resolves to its parent
// Therapy/GroupTherapy, anything else resolves to itself" happens -- previously duplicated
// verbatim across TransactionController::redirectUrlFor(), EnsureOrganizationCanPayForModelAction,
// ChargeOrganizationForModelAction, and TransactionService::initiateCharge(). Kept as its own
// action (not a private method on one of those) specifically so the routing decision in
// TransactionService and the hard precondition in ChargeOrganizationForModelAction can never
// silently drift apart by being edited independently.
class ResolveTransactionSubjectAction extends Action
{
    // Nullable return, not just nullable input -- a Session's own `for` relation is occasionally
    // null in the wild (defensively handled at every existing call site via `?->`), so this must
    // preserve that rather than turning a previously-tolerated null into a hard TypeError.
    public function execute(Therapy|GroupTherapy|Session|null $for): Therapy|GroupTherapy|null
    {
        return $for instanceof Session ? $for->for : $for;
    }

    // SCRUM-531 (review): what a payment was for, as a payment-history row and a receipt name it. Only a therapy,
    // session or group place is a subject -- anything else (an organisation's retainer settlement or payment-method
    // check) has none. Reads `for` as loaded (LoadTransactionSubjectsAction), so it never queries per row on its own.
    public function forTransaction(Transaction $transaction): Therapy|GroupTherapy|null
    {
        $for = $transaction->for;

        return $for instanceof Therapy || $for instanceof GroupTherapy || $for instanceof Session
            ? $this->execute($for)
            : null;
    }
}
