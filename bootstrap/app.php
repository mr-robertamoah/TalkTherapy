<?php

use App\Exceptions\AppException;
use App\Http\Middleware\EndStaleSessions;
use App\Http\Middleware\EnsureAccountIsNotSuspended;
use App\Http\Middleware\EnsureCheckInsAreEnabled;
use App\Http\Middleware\EnsureGoogleSignInIsEnabled;
use App\Http\Middleware\EnsureOrganizationRevenueShareIsEnabled;
use App\Http\Middleware\EnsureOrganizationsAreEnabled;
use App\Http\Middleware\EnsureSafetyFlagsAreEnabled;
use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\HandleInertiaRequestsV2;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RequireTermsAcceptance;
use App\Http\Middleware\RequireTwoFactorForAdmins;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\StoreVisitationMiddleware;
use App\Support\AppHost;
use App\Support\FailureResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        channels: __DIR__.'/../routes/channels.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // SCRUM-395/138: which proxies to trust is set in AppServiceProvider::boot, from config (SCRUM-413: an
        // env() read here returns nothing once config is cached, and the proxy would silently stop being trusted).

        // SCRUM-397: only our own host (APP_URL's, plus TRUSTED_HOSTS) once deployed; off for APP_ENV local and testing.
        $middleware->trustHosts(at: fn () => AppHost::trustedPatterns(), subdomains: false);

        $middleware->web(append: [
            // SCRUM-34b: a session ends when its account's password or two-factor state changes elsewhere. Before
            // anything reads the signed-in user.
            EndStaleSessions::class,
            // SCRUM-479: the request's language, from the user EndStaleSessions has already resolved (and let stay).
            SetLocale::class,
            HandleInertiaRequestsV2::class,
            AddLinkHeadersForPreloadedAssets::class,
            // SCRUM-359: after the session has started, so the signed-in user resolves.
            EnsureAccountIsNotSuspended::class,
            // SCRUM-34d: from the required date, an administrator without two-factor sign-in only reaches their own account
            // until it's set up -- inside Inertia's middleware, so a redirect after a PUT/PATCH/DELETE becomes a 303.
            RequireTwoFactorForAdmins::class,
            // SCRUM-586: someone who hasn't agreed to the current Terms of service is asked first. After the suspension
            // check (a suspended account goes to its own page) and the administrators' two-factor one.
            RequireTermsAcceptance::class,
        ]);

        $middleware->api(append: [
            EnsureFrontendRequestsAreStateful::class,
            // SCRUM-34b: the same for the app's own API calls (they share the browser session).
            EndStaleSessions::class,
            // SCRUM-479: the same for the app's JSON calls (their messages and validation errors).
            SetLocale::class,
            // \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
            SubstituteBindings::class,
            // SCRUM-359: after EnsureFrontendRequestsAreStateful has started the session.
            EnsureAccountIsNotSuspended::class,
            // SCRUM-34d: the same for the app's JSON calls.
            RequireTwoFactorForAdmins::class,
            // SCRUM-586: the same for the app's JSON calls.
            RequireTermsAcceptance::class,
        ]);

        $middleware->append(StoreVisitationMiddleware::class);

        // SCRUM-387: every /administrator page (routes/web.php).
        // SCRUM-32: and the safety flag routes, hidden until SAFETY_FLAGS_ENABLED. One call: alias() replaces.
        // SCRUM-452: google_sign_in, for the Google sign-in routes (SCRUM-454/455), hidden until GOOGLE_SIGN_IN_ENABLED.
        // SCRUM-533: no_store, Cache-Control: no-store on every response of a route (errors too) -- the reconciliation lists.
        // SCRUM-544: org_revenue_share, for the organisation payout account routes, hidden until PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED.
        // SCRUM-600: organizations, on every organisation route, hidden until ORGANIZATIONS_ENABLED (org_revenue_share is a sub-flag of it).
        $middleware->alias(['admin' => EnsureUserIsAdmin::class, 'organizations' => EnsureOrganizationsAreEnabled::class, 'org_revenue_share' => EnsureOrganizationRevenueShareIsEnabled::class, 'safety_flags' => EnsureSafetyFlagsAreEnabled::class, 'check_ins' => EnsureCheckInsAreEnabled::class, 'two_factor' => EnsureTwoFactorIsEnabled::class, 'google_sign_in' => EnsureGoogleSignInIsEnabled::class, 'no_store' => NoStore::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // SCRUM-544 (security review): a failed payout account or destination form must never flash the account number
        // or the tax number back into the session.
        $exceptions->dontFlash(['accountNumber', 'taxIdentificationNumber']);

        // SCRUM-374: the app's own refusals (AppException) answer the same way wherever they are
        // thrown -- the base Controller's failureResponse() for the controllers that catch them, this
        // for anything that doesn't (middleware, a controller with no try/catch). Both are
        // App\Support\FailureResponse. A real refusal (4xx) is expected and not reported; an
        // uncoded or 5xx one is a bug and still is (FailureResponse reports a 500).
        // Only for web requests: in a queued job or scheduled task a refusal is unexpected, and its
        // trace is the only record of why the job died.
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof AppException && FailureResponse::status($e) < 500 && ! app()->runningInConsole());
        $exceptions->dontReportDuplicates();
        $exceptions->render(fn (AppException $exception, Request $request) => FailureResponse::make($request, $exception));
        // SCRUM-41: asking for another verification link too often (6 a minute) is answered on the page it came from,
        // not with an error page.
        $exceptions->render(fn (ThrottleRequestsException $exception, Request $request) => $request->routeIs('verification.send') && ! $request->expectsJson()
            ? back()->with('status', 'verification-throttled')
            : null);
        // SCRUM-422: the limits on forms that check a password -- said on the form, under a key it always shows. A 303
        // (QA): the throttle answers before Inertia's middleware could turn a 302 into one, and a 302 after a PATCH or
        // DELETE repeats it -- a redirect loop.
        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            // SCRUM-455: and connecting or disconnecting Google, and "Set a password".
            $field = ['profile.update' => 'profile', 'profile.destroy' => 'password', 'password.confirm.store' => 'password',
                'profile.google.connect' => 'google', 'profile.google.disconnect' => 'google', 'profile.password.link' => 'password_link'][$request->route()?->getName()] ?? null;

            return $field && ! $request->expectsJson()
                ? back(303)->withErrors([$field => __('auth.too_many_tries')])
                : null;
        });
    })->create();
