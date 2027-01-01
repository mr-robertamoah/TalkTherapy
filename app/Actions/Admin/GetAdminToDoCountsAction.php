<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Actions\Guardianship\FindMinorsWithoutActiveGuardianAction;
use App\Actions\Request\EnsureUserCanRespondToRequestAction;
use App\Actions\Request\PreloadRequestListAction;
use App\Actions\SafeguardingException\EnsureCanManageSafeguardingExceptionAction;
use App\Actions\SafeguardingException\FindNoLongerNeededSafeguardingRequestsAction;
use App\Actions\Safety\GetSafetyFlagsAction;
use App\Enums\ContactStatusEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\HelpRequestStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\ReportStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Contact;
use App\Models\Counsellor;
use App\Models\CounsellorPayout;
use App\Models\Guardianship;
use App\Models\HelpRequest;
use App\Models\Organization;
use App\Models\Refund;
use App\Models\Report;
use App\Models\Request;
use App\Models\SessionEndReview;
use App\Models\Suspension;
use App\Models\User;
use App\Support\AdminInvolvement;
use App\Support\AdminRequestQueue;
use App\Support\BestEffort;
use App\Support\OrganizationsFeature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// SCRUM-387 (+ SCRUM-49): what is waiting on the administrators -- the admin overview's to-do list
// and the sidebar's badges. Each count is only worked out for a viewer allowed to see it.
//
// Caching: the counts every administrator shares are cached for a minute under one key, worked out
// with no viewer at all (the super-only request types are left out by construction), so it can't
// differ by who filled it; the super administrators' own counts have their own key. A count that
// depends on who is looking (an admin's own age verification is left out; the super administrator's
// "you can answer" depends on whom they counsel) is worked out every time or cached for that one
// person. Every one of those keys carries a generation that forget() moves on -- the Request model
// calls it when an admin queue request is created or changes status -- so a new or answered request
// shows straight away. The paused-minors count is expensive, so it is on the overview only (never a
// badge), cached for five minutes outside the generation: answering a request doesn't change it.
class GetAdminToDoCountsAction extends Action
{
    private const GENERATION_KEY = 'admin-todo:generation';

    private const PAUSED_MINORS_KEY = 'admin-todo:paused-minors';

    private const TTL_SECONDS = 60;

    private const PAUSED_MINORS_TTL_SECONDS = 300;

    public static function forget(): void
    {
        Cache::forever(self::GENERATION_KEY, Str::random(12));
    }

    // SCRUM-388/31: forget() once the current transaction commits (so a read in between can't cache
    // the old figures under the new generation), best effort (a cache failure never undoes the
    // change). For anything a count reads: admin queue requests (Request::adminQueueChanged()) and
    // counsellor verifications (revoked, ended).
    public static function forgetAfterCommit(array $context = []): void
    {
        DB::afterCommit(fn () => BestEffort::attempt(fn () => self::forget(), 'admin-todo-cache-forget', $context));
    }

    /**
     * The overview's to-do list: each item's count, what it is and where it is resolved (a route and
     * its pre-filter). Empty for a non-admin.
     *
     * @return array<int, array{key: string, label: string, count: int, route: ?string, params: array}>
     */
    public function execute(User $viewer): array
    {
        if (! $viewer->isAdmin()) {
            return [];
        }

        $counts = $this->counts($viewer, overview: true);

        // A queue type's count goes to its own page when it has one, else to the queue filtered to it.
        $requestItems = array_map(function (string $type) {
            $page = AdminRequestQueue::page($type);

            return [
                'key' => AdminRequestQueue::countKey($type),
                'label' => AdminRequestQueue::countLabel($type),
                'route' => $page['route'] ?? 'administrator.requests',
                'params' => $page ? [] : ['type' => $type],
            ];
        }, AdminRequestQueue::sharedTypes());

        $items = [
            ...$requestItems,
            // SCRUM-31: verifications ending soon with no re-verification asked for yet.
            ['key' => 'counsellorVerificationRenewals', 'label' => 'Counsellor verifications ending soon, not yet renewed', 'route' => 'administrator.counsellor_verification', 'params' => ['view' => 'renewals']],
            ['key' => 'reports', 'label' => 'Reports open or under review', 'route' => 'administrator.reports', 'params' => []],
            // SCRUM-580 (SCRUM-560 M2).
            ['key' => 'supportMessages', 'label' => 'Support messages not yet handled', 'route' => 'administrator.support_messages', 'params' => ['status' => ContactStatusEnum::open->value]],
            // SCRUM-558 (M5).
            ['key' => 'sessionEndReviews', 'label' => 'Sessions awaiting a decision', 'route' => 'administrator.session_end_reviews', 'params' => []],
            ['key' => 'suspensionAppeals', 'label' => 'Suspension appeals awaiting a decision', 'route' => 'administrator.suspensions', 'params' => []],
            ['key' => 'pausedMinors', 'label' => 'Paused minors with an open therapy and no exception', 'route' => 'administrator.safeguarding_exceptions', 'params' => []],
            ['key' => 'failedPayouts', 'label' => 'Failed payouts not yet paid again', 'route' => 'administrator.payouts', 'params' => []],
            ['key' => 'failedRefunds', 'label' => 'Failed refunds', 'route' => 'administrator.refund_requests', 'params' => []],
            // SCRUM-600: only while organisations are switched on.
            ...(OrganizationsFeature::enabled() ? [['key' => 'organizationBilling', 'label' => 'Organisations billing-suspended or with a failed invoice', 'route' => 'administrator.organization_billing', 'params' => []]] : []),
            // SCRUM-587 (M3): left out of the counts above because they involve the viewer or their care.
            ['key' => 'waitingForAnotherAdmin', 'label' => 'Waiting for another administrator (they involve you or someone in your care)', 'route' => null, 'params' => []],
        ];

        if ($viewer->isSuperAdmin()) {
            $queue = ['route' => 'administrator.requests', 'params' => ['type' => RequestTypeEnum::safeguardingException->value]];

            $items = [
                ...$items,
                ['key' => 'safeguardingAnswerable', 'label' => 'Safeguarding requests you can answer', ...$queue],
                ['key' => 'safeguardingInvolved', 'label' => 'Safeguarding requests you are involved in (another super administrator decides)', ...$queue],
                ['key' => 'safeguardingNoLongerNeeded', 'label' => 'Safeguarding requests no longer needed', 'route' => 'administrator.safeguarding_exceptions', 'params' => []],
                ['key' => 'failedJobs', 'label' => 'Failed background jobs', 'route' => null, 'params' => []],
            ];
        }

        return array_map(fn (array $item) => [...$item, 'count' => $counts[$item['key']] ?? 0], $items);
    }

    /**
     * The sidebar's badges: the cheap counts only. `requests` is everything in the queue still
     * pending that the viewer may see; `refunds` is the refund page's pending refund requests and
     * failed refunds together. Empty for a non-admin.
     *
     * @return array<string, int>
     */
    public function badges(User $viewer): array
    {
        if (! $viewer->isAdmin()) {
            return [];
        }

        $counts = $this->counts($viewer);
        $counsellorVerifications = AdminRequestQueue::countKey(RequestTypeEnum::counsellor->value);
        $organizationVerifications = AdminRequestQueue::countKey(RequestTypeEnum::organization->value);

        return [
            'requests' => array_sum(array_intersect_key($counts, AdminRequestQueue::countKeys(AdminRequestQueue::typesFor($viewer)))),
            $counsellorVerifications => $counts[$counsellorVerifications],
            // SCRUM-526: the Organisations item's badge. SCRUM-600: it and the billing one only while organisations are on.
            ...(OrganizationsFeature::enabled() ? [
                $organizationVerifications => $counts[$organizationVerifications] ?? 0,
                'organizationBilling' => $counts['organizationBilling'] ?? 0,
            ] : []),
            'refunds' => $counts['refundRequests'] + $counts['failedRefunds'],
            'reports' => $counts['reports'],
            'supportMessages' => $counts['supportMessages'],
            'sessionEndReviews' => $counts['sessionEndReviews'],
            'suspensionAppeals' => $counts['suspensionAppeals'],
            'failedPayouts' => $counts['failedPayouts'],
            // SCRUM-33 (TT-4.4b): never cached -- someone waiting for urgent help can't wait a minute -- and
            // per viewer: one they're involved in isn't counted (security review: it would tell a guardian).
            'helpRequests' => $this->waitingHelpRequestsFor($viewer),
            // SCRUM-32: the same -- never cached, per viewer, open safety flags nobody has acknowledged.
            ...(config('safety.enabled') ? ['safetyAlerts' => GetSafetyFlagsAction::new()->countOpenFor($viewer)] : []),
        ];
    }

    /** @return array<string, int> */
    public function counts(User $viewer, bool $overview = false): array
    {
        if (! $viewer->isAdmin()) {
            return [];
        }

        $generation = Cache::rememberForever(self::GENERATION_KEY, fn () => Str::random(12));

        $counts = Cache::remember("admin-todo:{$generation}:shared", self::TTL_SECONDS, fn () => $this->sharedCounts());

        // Person-scoped, so never under the shared key. SCRUM-587 (M3): what the viewer can't act on because it involves
        // them -- their own (an age verification, SCRUM-387), a ward's, a counsellor caring for them, a payment for their
        // care, a support message, report or appeal about it -- isn't on their list; the overview says how many wait for
        // another administrator instead.
        $involved = Cache::remember("admin-todo:{$generation}:involved:{$viewer->id}", self::TTL_SECONDS, fn () => $this->involvedCounts($viewer));
        foreach ($involved as $key => $count) {
            $counts[$key] = max(0, ($counts[$key] ?? 0) - $count);
        }
        $counts['waitingForAnotherAdmin'] = array_sum($involved);

        if ($viewer->isSuperAdmin()) {
            $counts = [
                ...$counts,
                ...Cache::remember("admin-todo:{$generation}:super", self::TTL_SECONDS, fn () => $this->superCounts()),
                ...Cache::remember("admin-todo:{$generation}:user:{$viewer->id}", self::TTL_SECONDS, fn () => $this->safeguardingSplit($viewer)),
            ];
        }

        if ($overview) {
            $counts['pausedMinors'] = Cache::remember(
                self::PAUSED_MINORS_KEY,
                self::PAUSED_MINORS_TTL_SECONDS,
                fn () => FindMinorsWithoutActiveGuardianAction::new()->withOpenTherapy()->count(),
            );
        }

        return $counts;
    }

    // The same for every administrator, and worked out without one: the admin queue's types every
    // administrator sees (Request::scopeOfAdminQueueTypes(), the queue's own rule) and the rest.
    private function sharedCounts(): array
    {
        $countKeys = AdminRequestQueue::countKeys(AdminRequestQueue::sharedTypes());

        $byType = Request::query()
            ->ofAdminQueueTypes(array_values($countKeys))
            ->wherePending()
            ->selectRaw('type, count(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        return [
            ...array_map(fn (string $type) => (int) ($byType[$type] ?? 0), $countKeys),
            'counsellorVerificationRenewals' => Counsellor::query()->whereRenewalDue()->count(),
            'reports' => Report::query()->whereIn('status', [ReportStatusEnum::open->value, ReportStatusEnum::under_review->value])->count(),
            // SCRUM-580: open support messages (forgotten when one is sent, handled or reopened).
            'supportMessages' => Contact::query()->where('status', ContactStatusEnum::open->value)->count(),
            // SCRUM-558 (M5): sessions whose end waits for an administrator's decision.
            'sessionEndReviews' => SessionEndReview::query()->open()->count(),
            'suspensionAppeals' => Suspension::query()->whereNotNull('appealed_at')->whereNull('appeal_decided_at')->count(),
            // A failed payout's earnings go back to pending but stay pointing at it until a later
            // payout claims them, so "still has pending earnings" means it hasn't been paid again yet.
            'failedPayouts' => CounsellorPayout::query()
                ->where('status', CounsellorPayoutStatusEnum::failed->value)
                // SCRUM-565 (SCRUM-561): a simulated payout's failure moved no money -- not on an administrator's list.
                ->whereReal()
                ->whereHas('earnings', fn ($query) => $query->where('status', CounsellorEarningStatusEnum::pending->value))
                ->count(),
            // Nothing retries a failed refund (RecordRefundStatusAction), so each one waits on a
            // person; the refund requests page lists them.
            // SCRUM-568 (SCRUM-561 M6): a simulated refund's failure moved no money -- not counted on the to-do badge (the
            // refund requests page still lists it, labelled, so testers see it).
            'failedRefunds' => Refund::query()->where('status', RefundStatusEnum::failed->value)->whereReal()->count(),
            // The organisation billing page lists both.
            'organizationBilling' => Organization::query()->needsBillingAttention()->count(),
        ];
    }

    private function waitingHelpRequestsFor(User $viewer): int
    {
        $waiting = HelpRequest::query()->whereStatus(HelpRequestStatusEnum::waiting)->get();
        if ($waiting->isEmpty()) {
            return 0;
        }

        // Their wards only when someone is waiting: most of the time the badge is one count.
        $wardIds = Guardianship::query()->where('guardian_id', $viewer->id)->pluck('ward_id')->map(fn ($id) => (int) $id)->all();

        return $waiting->reject(fn (HelpRequest $request) => $request->involvesAdmin($viewer, $wardIds))->count();
    }

    // SCRUM-587 (M3): by count key, the pending items the shared counts include that $viewer can't act on (the same rules
    // the lists mask by: Request::involvesAdmin, Contact::involvesAdmin, Report::involves, Suspension::involves).
    /** @return array<string, int> */
    private function involvedCounts(User $viewer): array
    {
        $types = AdminRequestQueue::sharedTypes();
        $requests = Request::query()->whereIn('id', AdminRequestQueue::involvedIds(Request::query()->ofAdminQueueTypes($types)->wherePending(), $viewer))
            ->selectRaw('type, count(*) as aggregate')->groupBy('type')->pluck('aggregate', 'type');

        $counts = [];
        foreach (AdminRequestQueue::countKeys($types) as $key => $type) {
            $counts[$key] = (int) ($requests[$type] ?? 0);
        }

        $counts['supportMessages'] = Contact::query()->where('status', ContactStatusEnum::open->value)
            ->whereIn('id', AdminInvolvement::contactIds($viewer))
            ->get()
            ->filter(fn (Contact $contact) => $contact->involvesAdmin($viewer))
            ->count();

        $counts['reports'] = Report::query()
            ->whereIn('status', [ReportStatusEnum::open->value, ReportStatusEnum::under_review->value])
            ->whereIn('id', AdminInvolvement::reportIds($viewer))
            ->get()
            ->filter(fn (Report $report) => $report->involves($viewer))
            ->count();

        // SCRUM-558 (M5): open reviews that aren't the viewer's to decide (SessionEndReview::hiddenFromIds, the queue's rule).
        $counts['sessionEndReviews'] = count(SessionEndReview::hiddenFromIds($viewer, SessionEndReview::query()->open()));

        $counts['suspensionAppeals'] = Suspension::query()->whereNotNull('appealed_at')->whereNull('appeal_decided_at')
            ->whereIn('id', AdminInvolvement::suspensionIds($viewer) ?: [0])->count();

        return array_filter($counts);
    }

    // Super administrators only, and the same for each of them.
    private function superCounts(): array
    {
        return [
            AdminRequestQueue::countKey(RequestTypeEnum::safeguardingException->value) => Request::query()->pendingSafeguardingException()->count(),
            // The safeguarding page's own list (FindNoLongerNeededSafeguardingRequestsAction).
            'safeguardingNoLongerNeeded' => FindNoLongerNeededSafeguardingRequestsAction::new()->execute()->count(),
            // SCRUM-49's "system health".
            'failedJobs' => DB::table('failed_jobs')->count(),
        ];
    }

    // Super administrators only, and person-scoped: one who counsels the minor (or sent the
    // request) can't answer it -- the same answer the queue's buttons get.
    private function safeguardingSplit(User $viewer): array
    {
        $pending = PreloadRequestListAction::new()->execute(Request::query()->pendingSafeguardingException()->get());
        $manage = EnsureCanManageSafeguardingExceptionAction::new()->remembering();
        $respond = EnsureUserCanRespondToRequestAction::new();
        $answerable = $pending->filter(fn (Request $request) => $respond->userCanRespond($viewer, $request, $manage))->count();

        return [
            'safeguardingAnswerable' => $answerable,
            'safeguardingInvolved' => $pending->count() - $answerable,
        ];
    }
}
