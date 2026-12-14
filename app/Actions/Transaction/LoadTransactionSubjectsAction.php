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
//
// SCRUM-535: safe to call again -- rows (and sessions) whose `for` is already loaded are skipped -- so a caller that
// needs subjects (OrganizationReconciliationMemberLabel) can make sure of them without depending on call order.
class LoadTransactionSubjectsAction extends Action
{
    public function execute(Collection $transactions): Collection
    {
        $missing = new Collection($transactions->reject(fn ($transaction) => $transaction->relationLoaded('for'))->all());

        if ($missing->isNotEmpty()) {
            $missing->load(['for' => fn (MorphTo $morphTo) => $this->subjects($morphTo, [Therapy::class, Session::class, GroupTherapy::class])]);
        }

        $this->loadSessionParents($transactions->pluck('for'));

        return $transactions;
    }

    // The Therapy/GroupTherapy each Session in $subjects belongs to (anything that isn't a Session is ignored) -- also
    // used for retainer invoice lines' sessions.
    public function loadSessionParents(iterable $subjects): void
    {
        $sessions = new Collection(collect($subjects)
            ->filter(fn ($subject) => $subject instanceof Session && ! $subject->relationLoaded('for'))
            ->all());

        if ($sessions->isNotEmpty()) {
            $sessions->load(['for' => fn (MorphTo $morphTo) => $this->subjects($morphTo, [Therapy::class, GroupTherapy::class])]);
        }
    }

    private function subjects(MorphTo $morphTo, array $types): MorphTo
    {
        $withTrashed = fn ($query) => $query->withTrashed();

        return $morphTo
            ->constrain(array_fill_keys($types, $withTrashed))
            ->morphWith([Therapy::class => ['counsellor']]);
    }
}
