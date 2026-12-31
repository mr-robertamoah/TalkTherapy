<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\DTOs\CreateSessionDTO;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\SessionException;
use App\Models\Session;
use App\Models\Transaction;

// SCRUM-592 (from the SCRUM-598 security review): a session's payment type (PAID/FREE) can't change once someone has a
// completed payment for that session -- nothing would refund them or tell them, and since SCRUM-597 a FREE session of a
// per-session paid therapy is open to unpaid members (and, in a public therapy, to anyone signed in). Resending the
// stored value is never refused.
class EnsureSessionPaymentTypeCanChangeAction extends Action
{
    public function execute(CreateSessionDTO $createSessionDTO): void
    {
        $session = $createSessionDTO->session;
        $paymentType = $createSessionDTO->paymentType;

        if (! $session || is_null($paymentType) || strtoupper($paymentType) === strtoupper((string) $session->payment_type)) {
            return;
        }

        $paid = Transaction::query()
            ->where('for_type', Session::class)
            ->where('for_id', $session->id)
            ->where('status', TransactionStatusEnum::success->value)
            ->exists();

        if ($paid) {
            throw new SessionException(__('sessions.payment_type_locked'), 422);
        }
    }
}
