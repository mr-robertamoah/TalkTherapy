<?php

namespace App\Actions\Guardianship;

use App\Actions\Action;
use App\Actions\Transaction\EnsureCanInitiateChargeAction;
use App\Actions\Transaction\EnsureCanPayForModelAction;
use App\DTOs\TransactionDTO;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\AppException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

// SCRUM-622 (SCRUM-593 M4): what a guardian could pay for on their minor ward's behalf right now, for the Guardian Hub's
// "Pay for <ward>" cards -- the ward's 1:1 therapies and group places paid per therapy, and the upcoming or current
// sessions of those paid per session, none of them paid yet. The caller has already checked the guardianship
// (ShowWardPayablesRequest).
//
// The database query only narrows the candidates (paid, not ended, no successful payment for the ward); whether each one
// may be paid is asked of the very checks a payment runs (EnsureCanPayForModelAction, EnsureCanInitiateChargeAction) with
// the guardian as payer and the ward as beneficiary, so the list never offers what the payment would refuse -- a 1:1
// the ward's organisation's retainer covers, a paused ward, the ward as counsellor, already paid, free, a group with no
// counsellor to share the payment yet. A refusal that passes on its own (409: the ward's organisation's charge for it is
// still open; 429: too many price-change refunds) keeps the card, and the Pay button shows the server's words. (Someone
// else's open checkout is only refused when a payment starts -- InitiatePaystackChargeAction -- so it keeps the card too.)
//
// A ward whose own account is suspended has nothing listed (the product owner's decision on SCRUM-622: they can't use the
// service while suspended, so nothing is bought for them).
class GetWardPayablesAction extends Action
{
    // The next sessions offered at a time (per-session therapies and groups together), counted after the checks below.
    public const SESSIONS_SHOWN = 10;

    // How many sessions (in start-time order) are checked at most to find them; and the therapies and groups (by id) each.
    public const SESSIONS_CHECKED = 50;

    public const SUBJECTS_CHECKED = 20;

    private const PASSING_REFUSALS = [409, 429];

    // One instance of each check for the whole list, so what they look up about the guardian once (the guardianship, the
    // price-change refunds they caused) isn't looked up again for every card.
    private EnsureCanPayForModelAction $mayPayCheck;

    private EnsureCanInitiateChargeAction $chargeCheck;

    /** @return Collection<int, Therapy|GroupTherapy|Session> */
    public function execute(User $guardian, User $ward): Collection
    {
        if ($ward->activeSuspension()) {
            return collect();
        }

        $this->mayPayCheck = EnsureCanPayForModelAction::new();
        $this->chargeCheck = EnsureCanInitiateChargeAction::new();

        $therapies = $this->unpaid(Therapy::query()->withoutHelpChats()->whereUser($ward), $ward)
            ->with('counsellor.user')
            ->orderBy('id')
            ->limit(self::SUBJECTS_CHECKED)
            ->get();
        $groups = $this->unpaid(GroupTherapy::query()->whereUser($ward), $ward)->orderBy('id')->limit(self::SUBJECTS_CHECKED)->get();

        $perTherapy = fn (Therapy|GroupTherapy $subject) => self::isPer($subject, TherapyPerPaymentEnum::therapy);
        $perSession = fn (Therapy|GroupTherapy $subject) => self::isPer($subject, TherapyPerPaymentEnum::session);

        $subjects = $therapies->filter($perTherapy)
            ->concat($groups->filter($perTherapy))
            ->filter(fn ($payable) => $this->mayPay($guardian, $ward, $payable));

        // The cap counts sessions that passed, so refused ones (say, a run covered by the ward's organisation) never hide
        // a payable one behind them.
        $sessions = collect();
        foreach ($this->upcomingSessions($therapies->filter($perSession), $groups->filter($perSession), $ward) as $session) {
            if ($this->mayPay($guardian, $ward, $session)) {
                $sessions->push($session);
            }

            if ($sessions->count() >= self::SESSIONS_SHOWN) {
                break;
            }
        }

        return $subjects->concat($sessions)->values();
    }

    // Paid, not ended, and no successful payment for the ward's place in it (a 1:1's only place is the ward's).
    private function unpaid(Builder $query, User $ward): Builder
    {
        return $query
            ->where('status', '!=', TherapyStatusEnum::ended->value)
            ->where('payment_type', TherapyPaymentTypeEnum::paid->value)
            ->whereDoesntHave('transactions', fn (Builder $q) => $q
                ->where('status', TransactionStatusEnum::success->value)
                ->where('user_id', $ward->id));
    }

    /**
     * @param  Collection<int, Therapy>  $therapies
     * @param  Collection<int, GroupTherapy>  $groups
     * @return Collection<int, Session>
     */
    private function upcomingSessions(Collection $therapies, Collection $groups, User $ward): Collection
    {
        if ($therapies->isEmpty() && $groups->isEmpty()) {
            return collect();
        }

        $sessions = $this->unpaidUpcomingSessions(Session::query(), $ward)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('for_type', Therapy::class)->whereIn('for_id', $therapies->modelKeys()))
                ->orWhere(fn (Builder $q) => $q->where('for_type', GroupTherapy::class)->whereIn('for_id', $groups->modelKeys())))
            ->orderBy('start_time')
            ->orderBy('id')
            ->limit(self::SESSIONS_CHECKED)
            ->get();

        // The therapy or group each belongs to, already loaded (its price, its label and the gate read it).
        // (A base collection: an Eloquent one's merge() re-keys by model id, and a therapy and a group can share one.)
        $owners = $therapies->toBase()->concat($groups)->keyBy(fn ($owner) => $owner::class.':'.$owner->id);

        return $sessions->each(fn (Session $session) => $session->setRelation('for', $owners->get($session->for_type.':'.$session->for_id)));
    }

    // SCRUM-624 (SCRUM-593 M6): whether this one thing would be among the guardian's pay cards for this ward right now --
    // the list's own rules, asked of one thing (a suspended ward has none; a therapy or group paid for as a whole, paid,
    // not ended and not yet paid for the ward; a session of one paid per session, itself paid, happening now or still to
    // come and not yet paid for the ward), then the same payment checks. So a ward's "Ask a guardian to pay" tells only the
    // guardians who will find it there. (The list's caps on how many it checks don't apply to one thing.)
    public function offers(User $guardian, User $ward, Therapy|GroupTherapy|Session $payable): bool
    {
        if ($ward->activeSuspension()) {
            return false;
        }

        $owner = $payable instanceof Session ? $payable->for : $payable;

        if (! $owner instanceof Therapy && ! $owner instanceof GroupTherapy) {
            return false;
        }

        $listed = $payable instanceof Session
            ? self::isPer($owner, TherapyPerPaymentEnum::session)
                && $this->unpaid($owner::query()->whereKey($owner->id), $ward)->exists()
                && $this->unpaidUpcomingSessions(Session::query()->whereKey($payable->id), $ward)->exists()
            : self::isPer($owner, TherapyPerPaymentEnum::therapy)
                && $this->unpaid($owner::query()->whereKey($owner->id), $ward)->exists();

        if (! $listed) {
            return false;
        }

        $this->mayPayCheck ??= EnsureCanPayForModelAction::new();
        $this->chargeCheck ??= EnsureCanInitiateChargeAction::new();

        return $this->mayPay($guardian, $ward, $payable);
    }

    // How a therapy or group is paid for (its payment_data's `per`).
    private static function isPer(Therapy|GroupTherapy $subject, TherapyPerPaymentEnum $per): bool
    {
        return data_get($subject->payment_data, 'per') === $per->value;
    }

    // Sessions that are paid, happening now or still to come, with no successful payment for the ward's place in them.
    private function unpaidUpcomingSessions(Builder $query, User $ward): Builder
    {
        return $query
            ->where('payment_type', TherapyPaymentTypeEnum::paid->value)
            // Happening now, or still to come.
            ->where(fn (Builder $q) => $q
                ->whereInSession()
                ->orWhere(fn (Builder $q) => $q
                    ->whereStatusIn([SessionStatusEnum::pending->value])
                    ->where('end_time', '>', now())))
            ->whereDoesntHave('transactions', fn (Builder $q) => $q
                ->where('status', TransactionStatusEnum::success->value)
                ->where('user_id', $ward->id));
    }

    private function mayPay(User $guardian, User $ward, Therapy|GroupTherapy|Session $payable): bool
    {
        $dto = TransactionDTO::new()->fromArray(['user' => $guardian, 'for' => $payable, 'beneficiary' => $ward]);

        try {
            $this->mayPayCheck->execute($dto);
            $this->chargeCheck->execute($dto);
        } catch (AppException $refusal) {
            return in_array($refusal->getCode(), self::PASSING_REFUSALS, true);
        }

        return true;
    }
}
