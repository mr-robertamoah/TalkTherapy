<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;

// SCRUM-529: eager-loads everything PaymentSubjectLabel needs for a page of transactions -- their `for`, a Session's
// parent Therapy/GroupTherapy (ResolveTransactionSubjectAction) and a Therapy's counsellor -- in a fixed number of
// queries, however many rows. Lifted from GetOrganizationFinancedTransactionsAction (SCRUM-241 reviewer finding: a
// real N+1 without it). Per-type morphWith() deliberately: each step only eager-loads a relation that exists on that
// type (GroupTherapy has no singular counsellor()). Subjects are loaded withTrashed: a payment for a therapy, session
// or group deleted since still happened, and keeps its label.
class LoadTransactionSubjectsAction extends Action
{
    public function execute(Collection $transactions): Collection
    {
        if ($transactions->isEmpty()) {
            return $transactions;
        }

        $withTrashed = fn ($query) => $query->withTrashed();

        $transactions->load(['for' => fn (MorphTo $morphTo) => $morphTo
            ->constrain([
                Therapy::class => $withTrashed,
                Session::class => $withTrashed,
                GroupTherapy::class => $withTrashed,
            ])
            ->morphWith([Therapy::class => ['counsellor']]),
        ]);

        $sessions = new Collection($transactions
            ->pluck('for')
            ->filter(fn ($subject) => $subject instanceof Session)
            ->all());

        if ($sessions->isNotEmpty()) {
            $sessions->load(['for' => fn (MorphTo $morphTo) => $morphTo
                ->constrain([
                    Therapy::class => $withTrashed,
                    GroupTherapy::class => $withTrashed,
                ])
                ->morphWith([Therapy::class => ['counsellor']]),
            ]);
        }

        return $transactions;
    }
}
