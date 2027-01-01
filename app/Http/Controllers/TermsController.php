<?php

namespace App\Http\Controllers;

use App\Services\SettingsService;
use App\Support\Money;
use App\Support\TermsOfService;
use App\Support\TherapyPrice;
use Inertia\Inertia;

// SCRUM-586: the Terms of service, readable by anyone (signed out, signed in, suspended, or not yet agreed). Every number
// they state is read here, on each request, from what the app actually uses -- never copies that could drift (as the
// privacy policy, SCRUM-368).
class TermsController extends Controller
{
    public function __invoke()
    {
        $settings = SettingsService::new();

        return Inertia::render('Terms', [
            'version' => TermsOfService::version(),
            'effectiveOn' => TermsOfService::effectiveOn(),
            'numbers' => [
                'verificationMonths' => (int) config('counsellor.verification_validity_months'),
                'platformFeePercent' => $settings->getPlatformFeePercentage(),
                'priceHoldMinutes' => TherapyPrice::PENDING_LOCK_MINUTES,
                // SCRUM-612: a payer coming back after this many hours starts a new hold.
                'priceHoldWindowHours' => TherapyPrice::FIRST_ATTEMPT_WINDOW_HOURS,
                'sessionEndConfirmHours' => (int) config('limits.session_end_auto_confirm_hours'),
                'closedAccountDays' => (int) config('user.closed_account_retention_days'),
                // "GHS 50.00 or USD 10.00": each supported currency's minimum, as a payout request checks it.
                'minimumPayouts' => collect(config('currencies.supported'))
                    ->map(fn (string $currency) => Money::format($settings->getMinimumPayoutAmount($currency), $currency))
                    ->values()
                    ->all(),
            ],
        ]);
    }
}
