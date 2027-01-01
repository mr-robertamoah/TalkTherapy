<?php

namespace App\Http\Middleware;

use App\Enums\ContactTypeEnum;
use App\Http\Resources\UserResource;
use App\Support\AdminNavigation;
use App\Support\InertiaHistory;
use App\Support\Locales;
use App\Support\OrganizationsFeature;
use App\Support\PasswordRules;
use App\Support\SimulatedPayments;
use App\Support\SupportEmail;
use App\Support\TermsOfService;
use App\Support\TwoFactorRequirement;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequestsV2 extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    // SCRUM-406: history encrypted when the browser can do it (InertiaHistory), and a signed-in person's pages are
    // never stored by the browser cache -- a cached full page carries its props in plain text, and the back button
    // after signing out could otherwise show it from there.
    public function handle(Request $request, Closure $next)
    {
        Inertia::encryptHistory(InertiaHistory::encrypts($request));

        $response = parent::handle($request, $next);

        if ($request->user() && InertiaHistory::isPage($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $userResource = $request->user()
            ? new UserResource($request->user())
            : null;

        if ($userResource) {
            $userResource->withoutWrapping();
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $userResource,
                // SCRUM-590: the whole account is suspended -- the layout then shows only what it may use (Privacy, Help
                // and support, Contact us, Sign out) and calls none of the app's API. Cached on the user for the request
                // (EnsureAccountIsNotSuspended has usually asked already).
                'suspended' => (bool) $request->user()?->activeSuspension(),
                // SCRUM-586: signed in but not yet agreed to the current Terms of service -- the layout then shows only what
                // is open before agreeing, as for a suspended account, and calls none of the app's API.
                'termsPending' => TermsOfService::pendingFor($request->user()),
            ],
            // SCRUM-153 (TT-7.2a): shared dynamically (not a hardcoded frontend mirror, unlike
            // useEnums.js's other enum lists) so config('currencies.supported') stays the single
            // source of truth -- a currency added/removed via SUPPORTED_CURRENCIES reaches every
            // currency picker without a frontend code change.
            'supportedCurrencies' => config('currencies.supported'),
            // SCRUM-479 (TT-9.3a): the language this page is in (SetLocale), the ones on offer (enabled only, each named
            // in itself), and the one the browser asks for when nothing has been chosen -- only ever offered, never
            // applied. No translations: those reach the page with its scripts, not in every response.
            'locale' => app()->getLocale(),
            'supportedLocales' => Locales::options(),
            'suggestedLocale' => $request->attributes->get(SetLocale::SUGGESTED),
            // SCRUM-485 (TT-9.3g): the one-time offer's lines, worded in the suggested language; null without a suggestion.
            'localeOffer' => fn () => Locales::offer($request->attributes->get(SetLocale::SUGGESTED)),
            // TT-3.1c/SCRUM-276: which VideoProviderInterface adapter is active, so the frontend
            // knows which provider SDK to dynamically import on join -- a deployment-level value,
            // not per-therapy/session, so it's shared globally like supportedCurrencies above
            // rather than threaded through as a page prop.
            'videoProvider' => config('video.provider'),
            // SCRUM-32: features switched on or off by the deployment (the safety flag waits for a legal read).
            // SCRUM-600: organisations -- every organisation link, section and badge reads this one prop.
            'features' => ['safetyFlags' => (bool) config('safety.enabled'), 'twoFactor' => (bool) config('auth.two_factor.enabled'), 'organizations' => OrganizationsFeature::enabled()],
            // SCRUM-35: what the password forms say before anyone types, from the same policy the server checks.
            'passwordPolicy' => PasswordRules::hints(),
            // SCRUM-561: payments are simulated on this server -- every page shows the "Testing: payments are off" banner.
            'paymentsSimulated' => SimulatedPayments::isOn(),
            // SCRUM-579: the one support address (config/support.php) -- the privacy page's contact, later the Contact us page's.
            'supportEmail' => SupportEmail::address(),
            // SCRUM-583: the "Contact us" form's types (value, name, when to pick it) -- the form is in both layouts.
            'contactTypes' => fn () => ContactTypeEnum::options(),
            // SCRUM-371: a failed page visit's message (Controller::failureResponse), shown by the layout.
            // Pulled: shown on the first page that renders, then gone (FailureResponse puts it).
            'failureAlert' => fn () => $request->hasSession() ? $request->session()->pull('failureAlert') : null,
            // SCRUM-583: the failure's code, when it has one the layout acts on (a "Contact support" link). Pulled, as failureAlert.
            'failureAlertCode' => fn () => $request->hasSession() ? $request->session()->pull('failureAlertCode') : null,
            // SCRUM-491: a page visit that succeeded with something to say after a redirect (e.g. deleting a therapy whose
            // recordings an open complaint keeps for now), shown by the layout. Pulled, as failureAlert.
            'successAlert' => fn () => $request->hasSession() ? $request->session()->pull('successAlert') : null,
            // SCRUM-41: the email-verification outcomes the layout's notice and toast show, from any page (a bare shared
            // `status` would collide with the pages that pass their own).
            'verificationStatus' => fn () => $request->hasSession() && in_array($request->session()->get('status'), ['verification-link-sent', 'verification-throttled', 'email-verified', 'email-change-confirmed', 'email-change-waiting', 'email-change-invalid', 'email-change-taken'], true)
                ? $request->session()->get('status')
                : null,
            // SCRUM-34d: for an administrator who still has to set up two-factor sign-in -- when it's required from, and
            // whether that's already passed (the layout's reminder, or the profile's "required now").
            'twoFactorRequirement' => fn () => TwoFactorRequirement::for($request->user()),
            ...$this->adminArea($request),
        ];
    }

    // SCRUM-387: the admin area's sidebar, on its pages only (null elsewhere -- always present, so
    // a value shared for one request can't linger into the next where the app is long-lived). Its
    // badges are not a prop: AdminLayout.vue fetches them from admin.badges once a page is up, so a
    // page never waits on the counts. Not a deferred prop either, on purpose (SCRUM-410): a deferred prop
    // loads through a partial reload, which runs the page's whole controller again.
    private function adminArea(Request $request): array
    {
        return [
            'adminNavigation' => fn () => $request->user() && $request->routeIs('administrator', 'administrator.*')
                ? AdminNavigation::for($request->user())
                : null,
        ];
    }
}
