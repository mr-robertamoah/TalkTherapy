<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\OrganizationBillingSuspendedException;
use App\Exceptions\PaymentRequiredException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

// SCRUM-524: "My sessions" -- the sessions still to come (or running now) across every therapy $user is the CLIENT of
// (Therapy::whereUser, a quick help chat excluded) and every group they created or are a current member of
// (GroupTherapy::whereUser: a member who left is not on `users`). Never a counsellor's own therapies (that is the
// counsellor calendar), never a ward's (guardians see those on the hub, through the existing ward lists). Ended
// therapies and finished sessions are left out. Earliest first; the first SHOWN of them and how many there are in all.
class GetClientUpcomingSessionsAction extends Action
{
    public const SHOWN = 50;

    /** @return array{total: int, items: Collection<int, Session>} */
    public function execute(User $user): array
    {
        $query = $this->query($user);

        $items = $query
            ->with('for')
            ->orderBy('start_time')
            ->orderBy('id')
            ->limit(self::SHOWN)
            ->get();

        $this->markPaymentLocked($items, $user);

        return [
            'total' => (clone $query)->count(),
            'items' => $items,
        ];
    }

    // Security review: a therapy or group whose page the strict payment gate keeps closed to $user keeps its sessions'
    // names closed too (a name can describe what is talked about). The row stays -- the time is theirs to know, and
    // opening it leads to the page that asks for payment -- but ClientSessionResource drops the name. Same check, and
    // same "the whole therapy" (PER_THERAPY) case, as EnsureUserHasAccessToTherapyAction's page load.
    private function markPaymentLocked(Collection $items, User $user): void
    {
        $locked = [];

        foreach ($items as $session) {
            $for = $session->for;

            // SCRUM-597: a FREE session is never behind the gate, even in a PER_THERAPY group whose page asks for payment.
            if (! $for || $session->payment_type === TherapyPaymentTypeEnum::free->value) {
                $session->paymentLocked = false;

                continue;
            }

            $key = $for::class.':'.$for->id;

            if (! array_key_exists($key, $locked)) {
                try {
                    EnsureStrictPaymentGateSatisfiedAction::new()->execute($for, $user);
                    $locked[$key] = false;
                } catch (PaymentRequiredException|OrganizationBillingSuspendedException) {
                    $locked[$key] = true;
                }
            }

            $session->paymentLocked = $locked[$key];
        }
    }

    private function query(User $user): Builder
    {
        $ended = TherapyStatusEnum::ended->value;

        return Session::query()
            ->withoutHelpChats()
            ->whereNotIn('status', SessionStatusEnum::finished())
            ->where('end_time', '>=', now())
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->where('for_type', Therapy::class)
                    ->whereIn('for_id', Therapy::query()->withoutHelpChats()->whereUser($user)->where('status', '!=', $ended)->select('id')))
                ->orWhere(fn (Builder $query) => $query
                    ->where('for_type', GroupTherapy::class)
                    ->whereIn('for_id', GroupTherapy::query()->whereUser($user)->where('status', '!=', $ended)->select('id'))));
    }
}
