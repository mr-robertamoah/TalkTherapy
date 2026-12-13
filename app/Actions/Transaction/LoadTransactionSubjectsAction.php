<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Models\Session;
use App\Models\Therapy;
use Illuminate\Database\Eloquent\Collection;

// SCRUM-529: eager-loads everything PaymentSubjectLabel needs for a page of transactions -- their `for`, a Session's
// parent Therapy/GroupTherapy (ResolveTransactionSubjectAction) and a Therapy's counsellor -- in a fixed number of
// queries, however many rows. Lifted from GetOrganizationFinancedTransactionsAction (SCRUM-241 reviewer finding: a
// real N+1 without it). loadMorph() rather than a nested dot-path deliberately: each step only eager-loads a relation
// that exists on that type (GroupTherapy has no singular counsellor()).
class LoadTransactionSubjectsAction extends Action
{
    public function execute(Collection $transactions): Collection
    {
        if ($transactions->isEmpty()) {
            return $transactions;
        }

        // loadMorph() only loads relations of an already-loaded morphTo -- the morphTo itself first, one query per type.
        $transactions->loadMissing('for');
        $transactions->loadMorph('for', [
            Therapy::class => ['counsellor'],
            Session::class => [],
        ]);

        $sessionSubjects = $transactions
            ->pluck('for')
            ->filter(fn ($subject) => $subject instanceof Session);

        if ($sessionSubjects->isNotEmpty()) {
            $sessions = (new Collection($sessionSubjects->all()))->loadMissing('for');
            $sessions->loadMorph('for', [
                Therapy::class => ['counsellor'],
            ]);
        }

        return $transactions;
    }
}
