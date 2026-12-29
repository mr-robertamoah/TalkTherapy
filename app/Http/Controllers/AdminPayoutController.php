<?php

namespace App\Http\Controllers;

use App\DTOs\GetCounsellorPayoutOverviewForAdminDTO;
use App\DTOs\GetModelsForAdminDTO;
use App\DTOs\SettingDTO;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\SettingsEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Requests\ReviewOrganizationPayoutAccountRequest;
use App\Http\Requests\StorePlatformFeeWaiverRequest;
use App\Http\Requests\UpdateMinimumPayoutAmountsRequest;
use App\Http\Requests\UpdatePlatformFeeRequest;
use App\Http\Resources\AdminPlatformFeeWaiverResource;
use App\Models\Counsellor;
use App\Models\CounsellorPayout;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use App\Services\OrganizationPayoutAccountService;
use App\Services\OrganizationPayoutService;
use App\Services\PayoutService;
use App\Services\PlatformFeeWaiverService;
use App\Services\SettingsService;
use App\Support\AdminListFilters;
use App\Support\SimulatedPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

class AdminPayoutController extends Controller
{
    // SCRUM-554: the page's tabs, in order (`?tab=`, the first by default). The organisation ones only while the
    // organisation revenue share is on.
    public const TABS = [
        'counsellors' => ['Counsellor payouts', ['payoutHistory']],
        'organisations' => ['Organisation payouts', ['payableOrganizations', 'organizationPayouts']],
        'accounts' => ['Payout accounts', ['organizationPayoutAccounts']],
        'waivers' => ['Commission-free periods', ['feeWaivers']],
        // SCRUM-569 (SCRUM-561 M7): records made while payments were simulated, apart from the real ones (the other tabs
        // list real payouts and balances only). Shown only while payments are simulated or once there is a simulated
        // payout or share (simulatedTabShown()).
        'simulated' => ['Simulated', ['simulatedPayoutHistory', 'simulatedPayableOrganizations', 'simulatedOrganizationPayouts']],
    ];

    public const DEFAULT_TAB = 'counsellors';

    private const REVENUE_SHARE_TABS = ['organisations', 'accounts'];

    // SCRUM-554: the page is in tabs (AdminTabs) -- only the active tab's lists are computed; the others are null.
    // Every list is paged (20 at a time) and filtered on its own, its page and filters in the URL under its prefix
    // (AdminListFilters): history_* (counsellor payouts: status, dates, search), waivers_* (status), accounts_*,
    // payable_* (organisation name), org_payouts_* (status, organisation name, dates). Each list is a closure, so a
    // partial reload of one (`only: [prop]`, as the filter bar, pager and tabs ask) computes only that one.
    public function index(Request $request)
    {
        $user = $request->user();
        if (is_null($user) || $user->isNotAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $dto = GetModelsForAdminDTO::new()->fromArray(['user' => $user]);
        $tabs = array_filter(self::TABS, fn (string $key) => match (true) {
            $key === 'simulated' => self::simulatedTabShown(),
            in_array($key, self::REVENUE_SHARE_TABS, true) => OrganizationPayoutAccountService::enabled(),
            default => true,
        }, ARRAY_FILTER_USE_KEY);
        $requested = $request->query('tab');
        $tab = is_string($requested) && array_key_exists($requested, $tabs) ? $requested : self::DEFAULT_TAB;
        $shown = fn (string $key, callable $list) => fn () => $tab === $key ? $list() : null;

        $payoutStatuses = CounsellorPayoutStatusEnum::values();
        $historyList = AdminListFilters::fromRequest($request, 'history', statuses: $payoutStatuses, search: true);
        $waiversList = AdminListFilters::fromRequest($request, 'waivers', statuses: PlatformFeeWaiverService::STATUSES);
        $accountsList = AdminListFilters::fromRequest($request, 'accounts');
        $payableList = AdminListFilters::fromRequest($request, 'payable');
        $organizationPayoutsList = AdminListFilters::fromRequest($request, 'org_payouts', statuses: $payoutStatuses);
        // SCRUM-569: the Simulated tab's lists, each with its own prefix (the same filters as their real twins).
        $simulatedHistoryList = AdminListFilters::fromRequest($request, 'sim_history', statuses: $payoutStatuses, search: true);
        $simulatedPayableList = AdminListFilters::fromRequest($request, 'sim_payable');
        $simulatedOrganizationPayoutsList = AdminListFilters::fromRequest($request, 'sim_org_payouts', statuses: $payoutStatuses);

        return Inertia::render('Admin/Payouts', [
            'tab' => $tab,
            // [{ key, label, props, count? }] -- props: the lists the tab shows (what switching to it reloads); the
            // accounts tab's badge: how many accounts wait for review (one count query).
            'tabs' => fn () => array_map(fn (string $key) => [
                'key' => $key,
                'label' => $tabs[$key][0],
                'props' => $tabs[$key][1],
                ...($key === 'accounts' ? ['count' => OrganizationPayoutAccountService::new()->countPendingForAdmin($dto), 'countLabel' => 'waiting for review'] : []),
            ], array_keys($tabs)),
            // SCRUM-527: the platform fee and minimum payouts are on their own page (AdminPlatformSettingsController).
            'payoutHistory' => $shown('counsellors', fn () => $historyList->toProp(PayoutService::new()->getPayoutsForAdmin($dto, $historyList))),
            // TT-7.10b/SCRUM-468: platform-wide commission-free periods -- every admin sees them, a super admin changes
            // them (AdminPlatformFeeWaiverController).
            'feeWaivers' => $shown('waivers', fn () => $waiversList->toProp(AdminPlatformFeeWaiverResource::collection(PlatformFeeWaiverService::new()->getPlatformWideForAdmin($waiversList)))),
            'canManageFeeWaivers' => $user->isSuperAdmin(),
            'feeWaiverReasonMax' => StorePlatformFeeWaiverRequest::REASON_MAX,
            // SCRUM-544 (P8-4): organisation payout accounts waiting for review -- null while the revenue share is off.
            'organizationPayoutAccounts' => $shown('accounts', fn () => OrganizationPayoutAccountService::new()->getPendingForAdmin($dto, $accountsList)),
            'organizationPayoutAccountReasonMax' => ReviewOrganizationPayoutAccountRequest::REASON_MAX,
            // SCRUM-545 (P8-5): organisations with revenue share to pay out, and organisation payouts -- each null while
            // the revenue share is off.
            'payableOrganizations' => $shown('organisations', fn () => OrganizationPayoutService::new()->getPayableOrganizationsForAdmin($dto, $payableList)),
            'organizationPayouts' => $shown('organisations', fn () => OrganizationPayoutService::new()->getOrganizationPayoutsForAdmin($dto, $organizationPayoutsList)),
            // SCRUM-569 (SCRUM-561 M7): the Simulated tab -- simulated counsellor payouts, organisations with a simulated
            // balance (payable only while payments are simulated) and simulated organisation payouts. The organisation
            // lists are null while the revenue share is off, as their real twins.
            'paymentsSimulatedNow' => SimulatedPayments::isOn(),
            'simulatedPayoutHistory' => $shown('simulated', fn () => $simulatedHistoryList->toProp(PayoutService::new()->getPayoutsForAdmin($dto, $simulatedHistoryList, simulated: true))),
            'simulatedPayableOrganizations' => $shown('simulated', fn () => OrganizationPayoutService::new()->getPayableOrganizationsForAdmin($dto, $simulatedPayableList, simulated: true)),
            'simulatedOrganizationPayouts' => $shown('simulated', fn () => OrganizationPayoutService::new()->getOrganizationPayoutsForAdmin($dto, $simulatedOrganizationPayoutsList, simulated: true)),
        ]);
    }

    // SCRUM-569: the Simulated tab, while payments are simulated or once a simulated payout or organisation share exists
    // (a testing server after the switch goes off still shows what was made). A real server has neither, so it never
    // shows the tab (SimulatedPayments::adminSectionShown()).
    private static function simulatedTabShown(): bool
    {
        return SimulatedPayments::adminSectionShown(
            CounsellorPayout::query()->whereSimulated(),
            OrganizationPayout::query()->whereSimulated(),
            OrganizationEarning::query()->whereSimulated(),
        );
    }

    public function counsellorOverview(Request $request, $counsellorId)
    {
        try {
            $overview = PayoutService::new()->getPayoutOverviewForAdmin(
                GetCounsellorPayoutOverviewForAdminDTO::new()->fromArray([
                    'user' => $request->user(),
                    'counsellor' => Counsellor::find($counsellorId),
                ])
            );

            return response()->json($overview);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    public function updatePlatformFee(UpdatePlatformFeeRequest $request)
    {
        try {
            SettingsService::new()->update(SettingDTO::new()->fromArray([
                'user' => $request->user(),
                'key' => SettingsEnum::platformFeePercentage,
                'value' => (string) $request->validated('percentage'),
            ]));

            return Redirect::back();
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::back()->withErrors(['alert' => $message]);
        }
    }

    // Always receives the full set of supported currencies (enforced by
    // UpdateMinimumPayoutAmountsRequest) -- SettingsEnum::minimumPayoutAmount is one JSON blob per
    // key, so a partial write would silently erase any currency left out of the request.
    public function updateMinimumPayoutAmounts(UpdateMinimumPayoutAmountsRequest $request)
    {
        try {
            $amounts = collect($request->validated('amounts'))
                ->mapWithKeys(fn (array $row) => [strtoupper($row['currency']) => (int) round($row['amount'] * 100)])
                ->toArray();

            SettingsService::new()->update(SettingDTO::new()->fromArray([
                'user' => $request->user(),
                'key' => SettingsEnum::minimumPayoutAmount,
                'value' => json_encode($amounts),
            ]));

            return Redirect::back();
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::back()->withErrors(['alert' => $message]);
        }
    }
}
