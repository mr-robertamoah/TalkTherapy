<?php

namespace App\Actions\GroupTherapy;

use App\Actions\Action;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\TherapyException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-599: the PER_SESSION twin of GetGroupTherapyPaymentRosterAction -- for each of a paid, per-session group's
// PAID sessions (newest first, PER_PAGE a page), each current member's standing for that session: `paid` (their own
// completed payment), `organisation` (a completed payment an organisation made for them, or their organisation's
// retainer covering this group's counsellors -- no payment needed) or `unpaid` (with the latest attempt's status, if
// any). Only this group's own counsellors (as the PER_THERAPY roster); members named by that roster's rule (a member's
// own anonymous opt-in is masked). Queries: the page of sessions, their transactions in one, and the retainer
// coverage once per member without a payment.
class GetGroupSessionPaymentRosterAction extends Action
{
    public const PER_PAGE = 5;

    public function execute(GroupTherapy $group, ?User $viewer, int $page = 1): LengthAwarePaginator
    {
        if (! $viewer?->counsellor || ! $group->isCounsellor($viewer->counsellor)) {
            throw TherapyException::notAllowed();
        }

        if ($group->payment_type !== TherapyPaymentTypeEnum::paid->value || data_get($group->payment_data, 'per') !== TherapyPerPaymentEnum::session->value) {
            throw new TherapyException(__('payments.session_roster.not_per_session'), 422);
        }

        $sessions = $group->sessions()
            ->where('payment_type', TherapyPaymentTypeEnum::paid->value)
            ->orderByDesc('start_time')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['id', 'name', 'status', 'start_time', 'end_time'], 'page', max(1, $page));

        $members = GetGroupTherapyPaymentRosterAction::members($group);

        // Newest first, so the first per (session, member) is their latest attempt.
        $transactions = Transaction::query()
            ->where('for_type', Session::class)
            ->whereIn('for_id', $sessions->getCollection()->modelKeys())
            ->whereIn('user_id', $members->modelKeys())
            ->latest('created_at')
            ->latest('id')
            ->get(['id', 'for_id', 'user_id', 'organization_id', 'status', 'created_at'])
            ->groupBy(fn (Transaction $transaction) => $transaction->for_id.':'.$transaction->user_id);

        $coverage = GetRetainerCoveringOrganizationAction::new();
        $retainer = [];
        $coveredByRetainer = function (User $member) use ($coverage, $group, &$retainer): bool {
            return $retainer[$member->id] ??= $coverage->execute($group, $member) !== null;
        };

        $sessions->setCollection($sessions->getCollection()->map(function (Session $session) use ($members, $transactions, $coveredByRetainer) {
            $rows = $members->map(function (User $member) use ($session, $transactions, $coveredByRetainer) {
                $attempts = $transactions->get($session->id.':'.$member->id);
                $paid = $attempts?->firstWhere('status', TransactionStatusEnum::success->value);

                $standing = match (true) {
                    $paid !== null => $paid->organization_id ? 'organisation' : 'paid',
                    $coveredByRetainer($member) => 'organisation',
                    default => 'unpaid',
                };

                return [
                    ...GetGroupTherapyPaymentRosterAction::identity($member),
                    'standing' => $standing,
                    'paymentStatus' => $paid?->status ?? $attempts?->first()?->status,
                ];
            })->values();

            return [
                'id' => $session->id,
                'name' => $session->name,
                'status' => $session->status,
                'startTime' => $session->start_time?->toIso8601String(),
                'members' => $rows->all(),
                'paidCount' => $rows->where('standing', '!=', 'unpaid')->count(),
            ];
        }));

        return $sessions;
    }
}
