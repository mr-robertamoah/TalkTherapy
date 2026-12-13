<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;

// SCRUM-527: Admin > Money > Platform settings -- the platform fee and the minimum payouts, moved off the Payouts page.
// Every administrator sees them; they are saved through AdminPayoutController's existing routes, where only a super
// administrator may change them (UpdateSettingAction), so `canEdit` only decides what the page offers.
class AdminPlatformSettingsController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if (is_null($user) || $user->isNotAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $settings = SettingsService::new()->getSettingsForAdmin();

        return Inertia::render('Admin/PlatformSettings', [
            'settings' => [
                'platformFeePercentage' => $settings['platformFeePercentage'],
                'minimumPayoutAmounts' => $settings['minimumPayoutAmounts'],
            ],
            'canEdit' => $user->isSuperAdmin(),
        ]);
    }
}
