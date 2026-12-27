<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Models\CounsellorPayoutAccount;
use App\Models\OrganizationAdminEvent;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

// SCRUM-553: what a platform administrator should know before approving each account on a page of the payout-account
// review list, in a fixed number of queries for the whole page (never per row):
// - `rosterChanges` since `rosterSince`: owners and admins added, removed or re-roled since the account's last approval
//   or the organisation's verification -- and never fewer than the last 90 days (security review L1) -- newest first;
//   a takeover usually removes people before it changes where the money goes;
// - `rosterBlocksApproval`: ReviewOrganizationPayoutAccountAction::rosterRefusal()'s answer, worked out from the same
//   rows (a removal or demotion in the last 72 hours, or one after the details were submitted);
// - `sharedWith`: how many OTHER organisations and how many counsellors give the same Paystack recipient -- the same
//   bank or mobile-money provider code and account number (recipient_fingerprint, a keyed hash), or the same Paystack
//   recipient code (which also covers rows made before fingerprints). Counts only: never who, or their details.
class GetPayoutAccountReviewWarningsAction extends Action
{
    /**
     * @param  Collection<int, OrganizationPayoutAccount>  $accounts  with organization loaded
     * @return array<int, array<string, mixed>> by account id
     */
    public function execute(Collection $accounts): array
    {
        if ($accounts->isEmpty()) {
            return [];
        }

        $organizationIds = $accounts->pluck('organization_id')->unique()->values();
        $floor = CarbonImmutable::now()->subDays(OrganizationAdminEvent::REVIEW_WINDOW_MIN_DAYS);

        $accountEvents = OrganizationPayoutAccountEvent::query()
            ->whereIn('organization_id', $organizationIds)
            ->whereIn('action', [OrganizationPayoutAccountEvent::APPROVED, OrganizationPayoutAccountEvent::CREATED, OrganizationPayoutAccountEvent::CHANGED])
            ->selectRaw('organization_id, action, max(created_at) as at')
            ->groupBy('organization_id', 'action')
            ->get()
            ->groupBy('organization_id');
        $lastAt = fn (int $organizationId, array $actions) => ($accountEvents->get($organizationId) ?? collect())
            ->whereIn('action', $actions)->max('at');

        // Per organisation: from its last approval, or else its verification -- but at least the last 90 days.
        $since = $accounts->mapWithKeys(function (OrganizationPayoutAccount $account) use ($lastAt, $floor) {
            $anchor = $lastAt($account->organization_id, [OrganizationPayoutAccountEvent::APPROVED]) ?? $account->organization?->verified_at;
            $anchor = $anchor ? CarbonImmutable::parse($anchor) : $floor;

            return [$account->organization_id => $anchor->lt($floor) ? $anchor : $floor];
        });

        $rosterChanges = OrganizationAdminEvent::query()
            ->whereIn('organization_id', $organizationIds)
            ->where('created_at', '>=', $since->min())
            ->with(['user', 'actor'])
            ->latest('created_at')
            ->latest('id')
            ->get()
            ->groupBy('organization_id');

        $fingerprints = $accounts->pluck('recipient_fingerprint')->filter()->unique()->values();
        $codes = $accounts->pluck('recipient_code')->filter()->unique()->values();
        // SCRUM-565 (SCRUM-561): only real accounts -- testers' made-up numbers on simulated ones are never a duplicate.
        $matching = fn ($query) => $query->whereReal()->where(fn ($query) => $query
            ->whereIn('recipient_fingerprint', $fingerprints)
            ->orWhereIn('recipient_code', $codes));

        $organizationAccounts = $matching(OrganizationPayoutAccount::query())->get(['id', 'organization_id', 'recipient_fingerprint', 'recipient_code']);
        $counsellorAccounts = $matching(CounsellorPayoutAccount::query())->get(['id', 'counsellor_id', 'recipient_fingerprint', 'recipient_code']);

        return $accounts->mapWithKeys(function (OrganizationPayoutAccount $account) use ($rosterChanges, $since, $lastAt, $organizationAccounts, $counsellorAccounts) {
            $from = $since[$account->organization_id];
            $events = ($rosterChanges->get($account->organization_id) ?? collect())
                ->filter(fn (OrganizationAdminEvent $event) => $event->created_at?->gte($from));

            return [$account->id => [
                'rosterSince' => $from->toJSON(),
                'rosterChanges' => $events->map(fn (OrganizationAdminEvent $event) => [
                    'action' => $event->action,
                    'person' => $event->user?->name,
                    'fromRole' => $event->from_role,
                    'toRole' => $event->to_role,
                    'by' => $event->actor?->name,
                    'at' => $event->created_at?->toJSON(),
                    'startsCooldown' => $event->isRemovalOrDemotion(),
                ])->values()->all(),
                'rosterBlocksApproval' => self::blocksApproval($events, $lastAt($account->organization_id, [OrganizationPayoutAccountEvent::CREATED, OrganizationPayoutAccountEvent::CHANGED])),
                'sharedWith' => [
                    'organizations' => $organizationAccounts
                        ->filter(fn ($other) => $other->organization_id !== $account->organization_id && self::sameRecipient($account, $other))
                        ->pluck('organization_id')->unique()->count(),
                    'counsellors' => $counsellorAccounts
                        ->filter(fn ($other) => self::sameRecipient($account, $other))
                        ->pluck('counsellor_id')->unique()->count(),
                ],
            ]];
        })->all();
    }

    // The same rule as ReviewOrganizationPayoutAccountAction::rosterRefusal(), from rows already loaded (the window
    // always covers the last 72 hours).
    private static function blocksApproval(Collection $events, mixed $submittedAt): bool
    {
        $removals = $events->filter(fn (OrganizationAdminEvent $event) => $event->isRemovalOrDemotion());
        $cooldownStart = now()->subHours(OrganizationAdminEvent::PAYOUT_ACCOUNT_COOLDOWN_HOURS);

        return $removals->contains(fn (OrganizationAdminEvent $event) => $event->created_at?->gt($cooldownStart)
            || ($submittedAt && $event->created_at?->gte(CarbonImmutable::parse($submittedAt))));
    }

    private static function sameRecipient(OrganizationPayoutAccount $account, object $other): bool
    {
        return ($account->recipient_fingerprint !== null && $account->recipient_fingerprint === $other->recipient_fingerprint)
            || ($account->recipient_code !== null && $account->recipient_code === $other->recipient_code);
    }
}
