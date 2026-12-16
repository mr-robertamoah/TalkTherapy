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
use App\Services\OrganizationPayoutAccountService;
use App\Services\OrganizationPayoutService;
use App\Services\PayoutService;
use App\Services\PlatformFeeWaiverService;
use App\Services\SettingsService;
use App\Support\AdminListFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

class AdminPayoutController extends Controller
{
    // SCRUM-554: every list on the page is paged (20 at a time) and filtered on its own, its page and filters in the URL
    // under its prefix (AdminListFilters): history_* (counsellor payouts: status, dates, search), waivers_* (status),
    // accounts_*, payable_* (organisation name), org_payouts_* (status, organisation name, dates). Each list is a closure,
    // so a partial reload of one (`only: [prop]`, as the filter bar and pager ask) computes only that one.
    public function index(Request $request)
    {
        $user = $request->user();
        if (is_null($user) || $user->isNotAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $dto = GetModelsForAdminDTO::new()->fromArray(['user' => $user]);
        $payoutStatuses = CounsellorPayoutStatusEnum::values();
        $historyList = AdminListFilters::fromRequest($request, 'history', statuses: $payoutStatuses, search: true);
        $waiversList = AdminListFilters::fromRequest($request, 'waivers', statuses: PlatformFeeWaiverService::STATUSES);
        $accountsList = AdminListFilters::fromRequest($request, 'accounts');
        $payableList = AdminListFilters::fromRequest($request, 'payable');
        $organizationPayoutsList = AdminListFilters::fromRequest($request, 'org_payouts', statuses: $payoutStatuses);

        return Inertia::render('Admin/Payouts', [
            // SCRUM-527: the platform fee and minimum payouts are on their own page (AdminPlatformSettingsController).
            'payoutHistory' => fn () => $historyList->toProp(PayoutService::new()->getPayoutsForAdmin($dto, $historyList)),
            // TT-7.10b/SCRUM-468: platform-wide commission-free periods -- every admin sees them, a super admin changes
            // them (AdminPlatformFeeWaiverController).
            'feeWaivers' => fn () => $waiversList->toProp(AdminPlatformFeeWaiverResource::collection(PlatformFeeWaiverService::new()->getPlatformWideForAdmin($waiversList))),
            'canManageFeeWaivers' => $user->isSuperAdmin(),
            'feeWaiverReasonMax' => StorePlatformFeeWaiverRequest::REASON_MAX,
            // SCRUM-544 (P8-4): organisation payout accounts waiting for review -- null while the revenue share is off.
            'organizationPayoutAccounts' => fn () => OrganizationPayoutAccountService::new()->getPendingForAdmin($dto, $accountsList),
            'organizationPayoutAccountReasonMax' => ReviewOrganizationPayoutAccountRequest::REASON_MAX,
            // SCRUM-545 (P8-5): organisations with revenue share to pay out, and organisation payouts -- each null while
            // the revenue share is off.
            'payableOrganizations' => fn () => OrganizationPayoutService::new()->getPayableOrganizationsForAdmin($dto, $payableList),
            'organizationPayouts' => fn () => OrganizationPayoutService::new()->getOrganizationPayoutsForAdmin($dto, $organizationPayoutsList),
        ]);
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
