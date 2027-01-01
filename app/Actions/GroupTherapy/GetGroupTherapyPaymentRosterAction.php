<?php

namespace App\Actions\GroupTherapy;

use App\Actions\Action;
use App\Enums\ConstantsEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\GroupTherapy;
use App\Models\User;
use Illuminate\Support\Collection;

// TT-7.4d-d/SCRUM-261: the counsellor-facing per-member payment roster. Architect finding
// (mandatory): must eager-load `users` together with EVERY member's transactions in one extra
// query and match them in PHP -- calling TherapyTrait::latestTransactionFor($member) in a loop
// over each member would reintroduce the exact N-query-per-member pattern
// GetCounsellorCalendarSessionsAction/TT-7.7e already had to fix twice.
//
// This action performs NO authorization of its own -- it always returns every member's real (or
// per-member-anonymized) identity unconditionally. It must only ever be called after the caller
// has independently verified the viewer is THIS group's own counsellor (see
// GroupTherapyResource's $isRosterEligibleCounsellor guard, its only call site today).
class GetGroupTherapyPaymentRosterAction extends Action
{
    public function execute(GroupTherapy $groupTherapy): array
    {
        $groupTherapy->loadMissing([
            'users',
            // TT-7.5b-b2/SCRUM-266: needed to synthesize the addedby-as-implicit-member entry
            // below. Doesn't add a query when addedby_type/id are null (MorphTo::getResults()
            // short-circuits) -- the fixed-query-count test below only ever exercises a group
            // that actually HAS an addedby, so this is exactly one more query than before, not
            // per-member.
            'addedby',
            // Ordered once, here -- ->first() per group below then picks each member's latest
            // without a second sort, mirroring latestTransactionFor()'s own `latest('created_at')`.
            'transactions' => fn ($query) => $query->latest('created_at'),
        ]);

        // Collection::groupBy() preserves each group's original (already-sorted) order -- since
        // the eager-load above already sorted every transaction newest-first, ->first() on each
        // group below is safe. This is a subtle enough property that a future refactor swapping
        // groupBy() for something else could silently break "latest wins" without realizing it.
        // SCRUM-595: never a duplicate refused as ALREADY_PAID (latestTransactionFor()'s rule) -- the place stays paid by the
        // payment before it, so the member doesn't show as awaiting payment. Filtered here, not on the shared relation.
        $latestTransactionByUserId = $groupTherapy->transactions
            ->reject(fn ($transaction) => $transaction->status === TransactionStatusEnum::alreadyPaid->value)
            ->groupBy('user_id');

        // SCRUM-266: the creator counts as a member (members()).
        return self::members($groupTherapy)->map(function ($member) use ($latestTransactionByUserId) {
            $transaction = $latestTransactionByUserId->get($member->id)?->first();

            return [
                ...self::identity($member),
                // Deliberately just "paymentStatus", not "viewerPaymentStatus" -- unlike
                // GroupTherapyResource's own field of that name (scoped to whoever is CURRENTLY
                // viewing), each roster row is already scoped to the specific member it describes,
                // so there is no separate "viewer" to distinguish it from. Never masked -- the
                // whole point of this roster is payment reconciliation, which stays meaningful for
                // an anonymous member even with their name/username withheld.
                'paymentStatus' => $transaction?->status,
                'transactionId' => $transaction?->id,
            ];
        })->values()->all();
    }

    // TT-7.5b-b2/SCRUM-266 (user-confirmed fix "at the source"): a User-type creator is
    // already an implicit member per GroupTherapy::getUsers()'s own long-standing convention
    // (pushes $addedby directly, no pivot row needed) -- this roster iterated the pivot
    // `users` relation alone, so a creator who never separately joined was invisible to
    // payment reconciliation entirely. Deliberately NOT fixed by attaching the creator to the
    // group_therapy_user pivot at creation time instead: that pivot row also drives
    // JoinGroupTherapyAction's max_users capacity check, and would have silently shrunk every
    // future group's real joinable capacity by one. $member->pivot is null for this
    // synthesized entry -- handled in identity().
    // SCRUM-599: shared with the per-session roster (GetGroupSessionPaymentRosterAction). The caller loads `users` and
    // `addedby` (loadMissing here otherwise).
    public static function members(GroupTherapy $groupTherapy): Collection
    {
        $groupTherapy->loadMissing(['users', 'addedby']);
        $members = $groupTherapy->users;
        if (
            $groupTherapy->addedby_type === User::class &&
            $groupTherapy->addedby &&
            ! $members->contains('id', $groupTherapy->addedby_id)
        ) {
            $members = $members->push($groupTherapy->addedby);
        }

        // SCRUM-599 (QA): never one of the group's own active counsellors, even one also listed as a member -- they run
        // the group and never pay into it (the payment gate's rule, EnsureUserHasAccessToTherapyAction::isClient). One
        // query for the group's counsellors.
        $counsellorUserIds = $groupTherapy->activeCounsellors()->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return $members->reject(fn (User $member) => in_array((int) $member->id, $counsellorUserIds, true))->values();
    }

    // Security review finding (user-confirmed, TT-7.4d-d): this roster's own approved
    // exception is scoped to the GROUP's `anonymous` flag only (GroupTherapyResource's
    // $isRosterEligibleCounsellor guard already ignores it entirely, by design). A
    // member's INDEPENDENT per-member opt-in (`group_therapy_user.anonymous`, the same
    // pivot flag MessageResource/RequestResource already mask identity for, from
    // everyone including the counsellor) is a separate signal this roster must still
    // respect -- deliberately NOT GroupTherapy::hidesIdentityOf(), which ORs in the
    // group-level flag too and would incorrectly mask everyone on an anonymous group.
    // SCRUM-599: the per-session roster names members the same way.
    /** @return array{id: int, fullName: string, username: ?string} */
    public static function identity(User $member): array
    {
        $isMemberAnonymous = (bool) ($member->pivot->anonymous ?? false);

        return [
            'id' => $member->id,
            // Deliberately hand-rolled rather than UserMiniResource (which carries
            // gender/country/dob/isUser -- fields this minimal, payment-only roster row
            // doesn't need) -- mirrors GroupTherapyResource's own masked-`addedby` shape
            // instead (id kept, name replaced) -- username additionally nulled here since,
            // unlike a bare id, a username is itself directly identifying.
            'fullName' => $isMemberAnonymous ? ConstantsEnum::anonymousUserLabel->value : $member->name,
            'username' => $isMemberAnonymous ? null : $member->username,
        ];
    }
}
