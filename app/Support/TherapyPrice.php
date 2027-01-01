<?php

namespace App\Support;

use App\Enums\TransactionStatusEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyPriceChange;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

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

    // Narrows a transactions query to the payments that lock a price: completed, or pending and recent.
    public static function lockingPayments(Builder $transactions): Builder
    {
        return $transactions->where(fn (Builder $query) => $query
            ->where('status', TransactionStatusEnum::success->value)
            ->orWhere(fn (Builder $query) => $query
                ->where('status', TransactionStatusEnum::pending->value)
                ->where('created_at', '>=', now()->subMinutes(self::PENDING_LOCK_MINUTES))));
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
