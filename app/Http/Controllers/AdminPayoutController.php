<?php

namespace App\Http\Controllers;

use App\DTOs\GetCounsellorPayoutOverviewForAdminDTO;
use App\DTOs\GetModelsForAdminDTO;
use App\DTOs\SettingDTO;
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
use App\Support\AdminSearch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

class AdminPayoutController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if (is_null($user) || $user->isNotAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $search = AdminSearch::term($request);
        $payouts = PayoutService::new()->getPayoutsForAdmin(
            GetModelsForAdminDTO::new()->fromArray(['user' => $user, 'search' => $search])
        );

        return Inertia::render('Admin/Payouts', [
            // SCRUM-527: the platform fee and minimum payouts are on their own page (AdminPlatformSettingsController).
            'payoutHistory' => $this->paginatedResource($payouts),
            'search' => $search ?? '',
            // TT-7.10b/SCRUM-468: platform-wide commission-free periods -- every admin sees them, a super admin changes
            // them (AdminPlatformFeeWaiverController).
            'feeWaivers' => AdminPlatformFeeWaiverResource::collection(PlatformFeeWaiverService::new()->getPlatformWideForAdmin())->resolve(),
            'canManageFeeWaivers' => $user->isSuperAdmin(),
            'feeWaiverReasonMax' => StorePlatformFeeWaiverRequest::REASON_MAX,
            // SCRUM-544 (P8-4): organisation payout accounts waiting for review -- { accounts, total, limit }, null while the
            // revenue share is off.
            'organizationPayoutAccounts' => OrganizationPayoutAccountService::new()->getPendingForAdmin(
                GetModelsForAdminDTO::new()->fromArray(['user' => $user])
            ),
            'organizationPayoutAccountReasonMax' => ReviewOrganizationPayoutAccountRequest::REASON_MAX,
            // SCRUM-545 (P8-5): organisations with revenue share to pay out, and recent organisation payouts -- null while the
            // revenue share is off.
            'organizationPayouts' => OrganizationPayoutService::new()->getAdminSection(
                GetModelsForAdminDTO::new()->fromArray(['user' => $user])
            ),
        ]);
    }

    public function payouts(Request $request)
    {
        try {
            return PayoutService::new()->getPayoutsForAdmin(
                GetModelsForAdminDTO::new()->fromArray(['user' => $request->user(), 'search' => AdminSearch::term($request)])
            );
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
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

    private function paginatedResource(AnonymousResourceCollection $resource): array
    {
        return $resource->response()->getData(true);
    }
}
