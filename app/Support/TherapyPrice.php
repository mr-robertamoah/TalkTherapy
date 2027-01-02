<?php

namespace App\Support;

use App\Actions\Transaction\GetPayableAmountAction;
use App\Enums\TransactionStatusEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyPriceChange;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

// SCRUM-592: a therapy's or group's price -- its payment type and payment_data's per, amount, currency and in-person
// amount. It locks once anyone has paid or is paying (a completed, or recent pending, payment for the therapy or
// group, or for one of its sessions,
// whoever paid -- a member, an organisation, a simulated payment) or a session has been held, whichever comes first:
// a change after that would leave the payments made attached to a price (or a kind of record: per therapy, per
// session) that no longer applies. Before then, every change is recorded (TherapyPriceChange).
final class TherapyPrice
{
    public const FIELDS = ['per', 'amount', 'currency', 'inPersonAmount'];

    public static function isLocked(Therapy|GroupTherapy $therapy): bool
    {
        return $therapy->sessionsHeld > 0 || self::hasCompletedPayment($therapy);
    }

    // SCRUM-592 (review, the coordinator's decision): a payment under way locks the price too -- a PENDING one started
    // within PENDING_LOCK_MINUTES (the codebase has no checkout expiry of its own; an hour is longer than any checkout
    // takes). An older pending one was abandoned and no longer counts.
    public const PENDING_LOCK_MINUTES = 60;

    // SCRUM-612 (the user's decision): the hour runs from a payer's FIRST attempt at paying for something, not their
    // latest -- starting a checkout again and again can't keep the price locked. "First" is the earliest attempt
    // within this rolling window (any outcome: pending, failed, abandoned), so the same payer coming back later (the
    // next morning) gets a fresh hour. With one live checkout per payer (InitiatePaystackChargeAction) and the cap on
    // automatic refunds (EnsureCanInitiateChargeAction), one account can hold a price for at most an hour in six.
    // See lockingPayments().
    public const FIRST_ATTEMPT_WINDOW_HOURS = 6;

    public static function hasCompletedPayment(Therapy|GroupTherapy $therapy): bool
    {
        return self::lockingPayments(Transaction::query())
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('for_type', $therapy::class)->where('for_id', $therapy->getKey()))
                ->orWhere(fn (Builder $query) => $query->where('for_type', Session::class)->whereIn('for_id', Session::withTrashed()
                    ->select('id')->where('for_type', $therapy::class)->where('for_id', $therapy->getKey()))))
            ->exists();
    }

    // SCRUM-592 (review): who may change the price -- whoever may update the therapy (EnsureCanUpdateTherapyAction):
    // its creator (a client, or a counsellor creator's account) or an administrator overseeing it. Only they are told
    // whether it is locked (the edit form's `priceLocked`): it says someone has paid.
    public static function mayEdit(?User $viewer, Therapy|GroupTherapy $therapy): bool
    {
        if (! $viewer) {
            return false;
        }

        return AdminAuthority::over($viewer, $therapy)
            || $viewer->is($therapy->addedby)
            || ($viewer->counsellor && $viewer->counsellor->is($therapy->addedby));
    }

    // SCRUM-605: takes the row lock a price change takes (TherapyService::updateTherapy, GroupTherapyService::
    // updateGroupTherapy: the therapy's or group's row, FOR UPDATE) on what $for's price belongs to -- the therapy or
    // group itself, or a session's -- and, for a session, then the session's own row (its payment type and online or
    // in-person type are part of its price: SessionService::updateSession changes them under the same two locks, in
    // the same order). The price read back from the locked rows is put on the loaded models, so an amount worked out
    // after this is the one a change can't replace until the caller's transaction ends. A pending payment recorded
    // before then locks the price (lockingPayments); a change that landed first is what the caller now reads. Call
    // inside a transaction.
    public static function lockForPayment(Therapy|GroupTherapy|Session $for): void
    {
        $owner = $for instanceof Session ? $for->for : $for;

        if ($owner) {
            $locked = $owner::query()->lockForUpdate()->find($owner->getKey(), ['id', 'payment_type', 'payment_data']);

            if ($locked) {
                $owner->forceFill(['payment_type' => $locked->payment_type, 'payment_data' => $locked->payment_data])
                    ->syncOriginalAttributes(['payment_type', 'payment_data']);
            }
        }

        if ($for instanceof Session) {
            $session = Session::query()->withTrashed()->lockForUpdate()->find($for->getKey(), ['id', 'payment_type', 'type']);

            if ($session) {
                $for->forceFill(['payment_type' => $session->payment_type, 'type' => $session->type])
                    ->syncOriginalAttributes(['payment_type', 'type']);
            }
        }
    }

    // Narrows a transactions query to the payments that lock a price: completed, or pending and recent -- started within
    // PENDING_LOCK_MINUTES, by a payer with no earlier attempt at the same thing (same payer, same therapy, group or
    // session) started before that hour but within FIRST_ATTEMPT_WINDOW_HOURS (SCRUM-612). An attempt refunded because
    // the price changed under it (PRICE_CHANGED) doesn't count as the first: the payer is asked to pay the new price, and
    // that attempt gets its own hour. An organisation's card charge (organization_id set) is made by the server, not
    // restarted by the member, so it always holds its hour and never counts as a member's earlier attempt -- the member's
    // own abandoned checkout can't take the hold away from a charge still being confirmed. SCRUM-619: "same payer" is the
    // same place (user_id, the beneficiary), whoever paid -- a client and their guardian taking turns share one first
    // attempt, so they can't extend the hold between them.
    public static function lockingPayments(Builder $transactions): Builder
    {
        $table = $transactions->getModel()->getTable();

        return $transactions->where(fn (Builder $query) => $query
            ->where("{$table}.status", TransactionStatusEnum::success->value)
            ->orWhere(fn (Builder $query) => $query
                ->where("{$table}.status", TransactionStatusEnum::pending->value)
                ->where("{$table}.created_at", '>=', now()->subMinutes(self::PENDING_LOCK_MINUTES))
                ->where(fn (Builder $query) => $query
                    ->whereNotNull("{$table}.organization_id")
                    ->orWhereNotExists(fn (QueryBuilder $earlier) => $earlier->selectRaw('1')
                        ->from("{$table} as earlier_attempts")
                        ->whereColumn('earlier_attempts.user_id', "{$table}.user_id")
                        ->whereColumn('earlier_attempts.for_type', "{$table}.for_type")
                        ->whereColumn('earlier_attempts.for_id', "{$table}.for_id")
                        ->whereNull('earlier_attempts.organization_id')
                        ->where('earlier_attempts.status', '!=', TransactionStatusEnum::priceChanged->value)
                        ->where('earlier_attempts.created_at', '<', now()->subMinutes(self::PENDING_LOCK_MINUTES))
                        ->where('earlier_attempts.created_at', '>=', now()->subHours(self::FIRST_ATTEMPT_WINDOW_HOURS))))));
    }

    // SCRUM-612: the price a payment is started at, as stored on it (transactions.price_snapshot) -- a
    // GetPayableAmountAction result with the amount in minor units (see normaliseSnapshot()).
    /** @return array{paymentType: ?string, per: ?string, amount: ?int, currency: ?string} */
    public static function snapshotOfPayable(array $payable): array
    {
        return self::normaliseSnapshot([
            ...$payable,
            'amount' => is_numeric($payable['amount'] ?? null) ? Money::toMinor($payable['amount']) : null,
        ]);
    }

    // SCRUM-612: whether the price of what $transaction pays for is no longer the one it was started at (its
    // price_snapshot) -- checked when a success comes back (RecordTransactionStatusAction), under the row locks a price
    // change takes (lockForPayment), so a change can't land between this answer and the success being recorded. Call
    // inside a transaction. A payment with no snapshot (started before SCRUM-612) or whose therapy, group or session is
    // gone (deleted: Transaction::for doesn't load it) is never said to have changed -- it is accepted as before.
    public static function changedSinceStart(Transaction $transaction): bool
    {
        $stored = $transaction->price_snapshot;
        $for = is_array($stored) ? $transaction->for : null;

        if (! ($for instanceof Therapy || $for instanceof GroupTherapy || $for instanceof Session)) {
            return false;
        }

        self::lockForPayment($for);

        return self::snapshotOfPayable(GetPayableAmountAction::new()->execute($for)) !== self::normaliseSnapshot($stored);
    }

    // SCRUM-612: whether $payable (a GetPayableAmountAction result) is the price $transaction was started at.
    public static function isPriceOf(Transaction $transaction, array $payable): bool
    {
        return is_array($transaction->price_snapshot)
            && self::normaliseSnapshot($transaction->price_snapshot) === self::snapshotOfPayable($payable);
    }

    // One shape for a snapshot, new or read back from JSON (amount already in minor units): the four keys in order, the
    // amount an integer and the currency upper-cased, so two snapshots of the same price are identical.
    /** @return array{paymentType: ?string, per: ?string, amount: ?int, currency: ?string} */
    private static function normaliseSnapshot(array $snapshot): array
    {
        return [
            'paymentType' => $snapshot['paymentType'] ?? null,
            'per' => $snapshot['per'] ?? null,
            'amount' => is_numeric($snapshot['amount'] ?? null) ? (int) $snapshot['amount'] : null,
            'currency' => is_string($snapshot['currency'] ?? null) ? strtoupper($snapshot['currency']) : null,
        ];
    }

    /** @return array{paymentType: ?string, per: mixed, amount: ?float, currency: mixed, inPersonAmount: ?float} */
    public static function snapshot(Therapy|GroupTherapy $therapy): array
    {
        $data = $therapy->payment_data ?? [];

        return [
            'paymentType' => $therapy->payment_type,
            'per' => data_get($data, 'per') ?: null,
            'amount' => self::number(data_get($data, 'amount')),
            'currency' => data_get($data, 'currency') ?: null,
            'inPersonAmount' => self::number(data_get($data, 'inPersonAmount')),
        ];
    }

    // Whether $changes (null: left unchanged, as an update's DTO sends it) would change the price: a payment type
    // other than the stored one, or a price field other than the stored one.
    public static function wouldChange(Therapy|GroupTherapy $therapy, ?string $paymentType, array $changes): bool
    {
        $current = self::snapshot($therapy);

        if (! is_null($paymentType) && $paymentType !== $current['paymentType']) {
            return true;
        }

        foreach (self::FIELDS as $field) {
            $value = $changes[$field] ?? null;
            if (is_null($value)) {
                continue;
            }

            $changed = in_array($field, ['amount', 'inPersonAmount'], true)
                ? self::number($value) !== $current[$field]
                : (string) $value !== (string) $current[$field];

            if ($changed) {
                return true;
            }
        }

        return false;
    }

    // Records the change from $old (a snapshot taken before the update) to the therapy's price now, if there is one.
    public static function recordChange(Therapy|GroupTherapy $therapy, array $old, ?User $by): void
    {
        $new = self::snapshot($therapy);

        if ($new === $old) {
            return;
        }

        TherapyPriceChange::query()->create([
            'for_type' => $therapy::class,
            'for_id' => $therapy->getKey(),
            'changed_by_id' => $by?->id,
            'old' => $old,
            'new' => $new,
        ]);
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value != 0.0 ? (float) $value : null;
    }
}
