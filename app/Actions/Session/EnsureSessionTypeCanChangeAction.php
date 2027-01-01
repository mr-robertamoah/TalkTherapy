<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Actions\Transaction\GetPayableAmountAction;
use App\DTOs\CreateSessionDTO;
use App\Exceptions\SessionException;
use App\Models\Session;
use App\Models\Transaction;
use App\Support\TherapyPrice;

// SCRUM-605 (review, part of M1): a session's online/in-person type is part of its price when the two are priced
// differently (inPersonAmount) -- so, like its payment type (EnsureSessionPaymentTypeCanChangeAction), it can't change
// once someone has a completed (or recent pending) payment for the session, if the change would change what
// GetPayableAmountAction charges for it. A change that keeps the amount is allowed. Run under the price's row locks
// (SessionService::updateSession, TherapyPrice::lockForPayment).
class EnsureSessionTypeCanChangeAction extends Action
{
    public function execute(CreateSessionDTO $createSessionDTO): void
    {
        $session = $createSessionDTO->session;
        $type = $createSessionDTO->type;

        if (! $session || is_null($type) || $type === $session->type) {
            return;
        }

        $changed = clone $session;
        $changed->type = $type;

        if (GetPayableAmountAction::new()->execute($changed)['amount'] === GetPayableAmountAction::new()->execute($session)['amount']) {
            return;
        }

        $paid = TherapyPrice::lockingPayments(Transaction::query())
            ->where('for_type', Session::class)
            ->where('for_id', $session->id)
            ->exists();

        if ($paid) {
            throw new SessionException(__('sessions.type_locked'), 422);
        }
    }
}
