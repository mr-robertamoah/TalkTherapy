<?php

namespace App\Actions\Guardianship;

use App\Actions\Action;
use App\Actions\Transaction\EnsureCanPayForModelAction;
use App\DTOs\TransactionDTO;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\TransactionException;
use App\Models\GroupTherapy;
use App\Models\GuardianPaymentAsk;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\WardAskedGuardianToPayNotification;
use App\Support\PayableSubject;
use App\Support\SimulatedPayments;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

// SCRUM-624 (SCRUM-593 M6): a minor asks their guardians to pay for one of their places -- a 1:1 therapy, a group place or
// a session (the ward's "Ask a guardian to pay", as SCRUM-313's group video consent request). Only the guardians who
// would find it among their pay cards right now are told (GetWardPayablesAction::offers -- the payment's own checks,
// with the guardian as payer and the ward as beneficiary; a suspended ward has none, and a suspended guardian isn't one
// that counts), once per place a day (asking again sooner says it has been asked) and for at most ASKS_PER_DAY places
// a day. Never for a place whose payments are simulated (nothing to pay). When someone pays, the ward is told as for any
// guardian's payment (SCRUM-621's PaymentMadeForYouNotification).
class AskGuardiansToPayAction extends Action
{
    public const ASK_AGAIN_AFTER_HOURS = 24;

    // How many places a ward may ask about in ASK_AGAIN_AFTER_HOURS, all together.
    public const ASKS_PER_DAY = 5;

    // Whether the guardians were told now (false: they already were, in the last ASK_AGAIN_AFTER_HOURS).
    public function execute(User $ward, Therapy|GroupTherapy|Session $payable): bool
    {
        $this->ensureItIsTheirPlace($ward, $payable);

        // The product owner's decision: while a place's payments are simulated, the ward's own button ("Continue") opens
        // it for free, so there is nothing for a guardian to pay.
        if (SimulatedPayments::appliesTo($payable)) {
            throw new TransactionException(__('guardian.pay.ask.simulated'), 422);
        }

        if ($payable->transactions()->where('status', TransactionStatusEnum::success->value)->where('user_id', $ward->id)->exists()) {
            throw new TransactionException(__('guardian.pay.ask.already_paid'), 422);
        }

        // Their guardians that count while they are a minor (a guardian whose own account is suspended doesn't count --
        // Guardianship::scopeActive).
        $guardians = $ward->guardiansWhileMinor();

        if ($guardians->isEmpty()) {
            throw new TransactionException(__('guardian.pay.ask.no_guardian'), 422);
        }

        $payableBy = GetWardPayablesAction::new();
        $guardians = $guardians->filter(fn (User $guardian) => $payableBy->offers($guardian, $ward, $payable))->values();

        if ($guardians->isEmpty()) {
            throw new TransactionException(__('guardian.pay.ask.none_can_pay'), 422);
        }

        $subject = PayableSubject::of($payable);
        $claim = $this->claim($ward, $subject, (int) $payable->getKey());

        if ($claim === false) {
            return false;
        }

        try {
            Notification::send($guardians, new WardAskedGuardianToPayNotification($ward->id, $subject, (int) $payable->getKey()));
        } catch (Throwable $exception) {
            // Nobody was told: they can ask again straight away.
            $this->release($ward, $subject, (int) $payable->getKey(), $claim);

            throw $exception;
        }

        return true;
    }

    // The payment's own check of whose place it is, with the ward paying for themselves: a participant on the client side
    // (not a counsellor on it). Anyone else gets its generic refusal, worded for asking.
    private function ensureItIsTheirPlace(User $ward, Therapy|GroupTherapy|Session $payable): void
    {
        try {
            EnsureCanPayForModelAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $ward, 'for' => $payable]));
        } catch (TransactionException $refusal) {
            if ($refusal->getCode() === 403) {
                throw new TransactionException(__('guardian.pay.ask.not_yours'), 403);
            }

            throw $refusal;
        }
    }

    // Marks the place as asked for now, unless it was in the last ASK_AGAIN_AFTER_HOURS (false), or the ward has already
    // asked for ASKS_PER_DAY places in that time (a 422, security review L1: a ward can't flood their guardians across
    // many places). Under a lock on the ward's own row, so two presses at once -- for one place or several -- are counted
    // one after the other and tell the guardians once. Returns when the place was last asked before (null: never).
    private function claim(User $ward, string $subject, int $payableId): Carbon|null|false
    {
        return DB::transaction(function () use ($ward, $subject, $payableId) {
            User::query()->withTrashed()->whereKey($ward->id)->lockForUpdate()->first(['id']);

            $now = now();
            $since = $now->copy()->subHours(self::ASK_AGAIN_AFTER_HOURS);
            $keys = ['ward_id' => $ward->id, 'payable_type' => $subject, 'payable_id' => $payableId];
            $row = GuardianPaymentAsk::query()->where($keys)->first();

            if ($row && $row->asked_at->gt($since)) {
                return false;
            }

            if (GuardianPaymentAsk::query()->where('ward_id', $ward->id)->where('asked_at', '>', $since)->count() >= self::ASKS_PER_DAY) {
                throw new TransactionException(__('guardian.pay.ask.too_many'), 422);
            }

            $previous = $row?->asked_at;
            $row ? $row->update(['asked_at' => $now]) : GuardianPaymentAsk::query()->create([...$keys, 'asked_at' => $now]);

            return $previous;
        });
    }

    private function release(User $ward, string $subject, int $payableId, ?Carbon $previous): void
    {
        $row = GuardianPaymentAsk::query()->where(['ward_id' => $ward->id, 'payable_type' => $subject, 'payable_id' => $payableId]);

        $previous ? $row->update(['asked_at' => $previous]) : $row->delete();
    }
}
