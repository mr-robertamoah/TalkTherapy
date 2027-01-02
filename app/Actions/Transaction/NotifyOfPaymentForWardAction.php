<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Models\Transaction;
use App\Notifications\PaymentForWardConfirmedNotification;
use App\Notifications\PaymentMadeForYouNotification;
use App\Support\GuardianPayment;

// SCRUM-621 (SCRUM-593 M3; the product owner's decisions): once a payment a guardian made for their ward's place has
// succeeded, the ward is told ("Your guardian <name> paid for <what>") and the guardian gets a confirmation. Nobody
// else: the ward's other guardians see "Paid by another guardian" in the ward's payments, and the counsellor, the
// other members and any organisation never learn who paid. A payment the ward (or their organisation) made sends
// nothing here.
//
// Called only from RecordTransactionStatusAction, on the one transition to SUCCESS, through BestEffortAfterCommit: it
// runs once the success is committed (a rolled-back success tells nobody), and a failure here is reported, never
// thrown, so a notice can't undo or hold up the payment. Each notice saves only the payment's id; its words are built
// from the live records (GuardianPayment).
class NotifyOfPaymentForWardAction extends Action
{
    public function execute(Transaction $transaction): void
    {
        if (! GuardianPayment::applies($transaction)) {
            return;
        }

        // Read afresh (deleted accounts left out): whatever the caller had loaded, a deleted account is told nothing.
        $transaction->user()->first()?->notify(new PaymentMadeForYouNotification($transaction));
        $transaction->payer()->first()?->notify(new PaymentForWardConfirmedNotification($transaction));
    }
}
