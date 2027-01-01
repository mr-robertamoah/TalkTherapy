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
// retainer covering this group's counsellors -- no payment needed), `joined_later` (they joined after it started:
// GetGroupTherapyMemberJoinDateAction) or `unpaid` (with the latest attempt's status, if any). Only this group's own
// counsellors (shownTo(), as the PER_THERAPY roster); members named by that roster's rule (a member's own anonymous
// opt-in is masked). Queries: the page of sessions, their transactions in one, the members' join dates, and the
// retainer coverage once per member without a payment.
class GetGroupSessionPaymentRosterAction extends Action
{
    public const PER_PAGE = 5;

    public function execute(GroupTherapy $group, ?User $viewer, int $page = 1): LengthAwarePaginator
    {
        if (! self::shownTo($group, $viewer)) {
            throw self::isPaidPerSession($group)
                ? TherapyException::notAllowed()
                : new TherapyException(__('payments.session_roster.not_per_session'), 422);
        }

        $sessions = $group->sessions()
            ->where('payment_type', TherapyPaymentTypeEnum::paid->value)
            ->orderByDesc('start_time')
            ->orderByDesc('id')
            // SCRUM-595: and what a session's price is read from (GroupPlacePrice -- an organisation's group place cap).
            ->paginate(self::PER_PAGE, ['id', 'name', 'status', 'start_time', 'end_time', 'for_type', 'for_id', 'type', 'payment_type'], 'page', max(1, $page));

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

        $joinDates = GetGroupTherapyMemberJoinDateAction::new();
        $joined = $members->mapWithKeys(fn (User $member) => [$member->id => $joinDates->execute($group, $member)]);

        // SCRUM-595 (review N3): each member's retainers are read once (coverageFor), then asked per session -- the
        // organisation's group place cap is checked against that session's price. The page's sessions share the group, so
        // reading a session's price loads nothing more.
        $coverage = GetRetainerCoveringOrganizationAction::new();
        $sessions->getCollection()->each(fn (Session $session) => $session->setRelation('for', $group));
        $retainers = [];
        $coveredByRetainer = function (User $member, Session $session) use ($coverage, $group, &$retainers): bool {
            $retainers[$member->id] ??= $coverage->coverageFor($member);

            return $coverage->coveringOrganization($retainers[$member->id], $group, $member, $session) !== null;
        };

        $sessions->setCollection($sessions->getCollection()->map(function (Session $session) use ($members, $transactions, $coveredByRetainer, $joined) {
            $rows = $members->map(function (User $member) use ($session, $transactions, $coveredByRetainer, $joined) {
                $attempts = $transactions->get($session->id.':'.$member->id);
                $paid = $attempts?->firstWhere('status', TransactionStatusEnum::success->value);
                // Review: a member who joined after the session started was never expected to pay for it.
                $joinedLater = $joined->get($member->id) && $session->start_time && $session->start_time->lt($joined->get($member->id));

                $standing = match (true) {
                    $paid !== null => $paid->organization_id ? 'organisation' : 'paid',
                    $joinedLater => 'joined_later',
                    $coveredByRetainer($member, $session) => 'organisation',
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
                'paidCount' => $rows->whereIn('standing', ['paid', 'organisation'])->count(),
                // Those expected to pay for it: everyone but members who joined after it.
                'expectedCount' => $rows->where('standing', '!=', 'joined_later')->count(),
            ];
        }));

        return $sessions;
    }

    // The one rule for who sees this roster (also GroupTherapyResource's seesSessionPaymentRoster): a paid, per-session
    // group's own counsellors.
    public static function shownTo(GroupTherapy $group, ?User $viewer): bool
    {
        return self::isPaidPerSession($group)
            && (bool) $viewer?->counsellor
            && $group->isCounsellor($viewer->counsellor);
    }

    private static function isPaidPerSession(GroupTherapy $group): bool
    {
        return $group->payment_type === TherapyPaymentTypeEnum::paid->value
            && data_get($group->payment_data, 'per') === TherapyPerPaymentEnum::session->value;
    }
}
