<?php

namespace App\Http\Middleware;

use App\Support\RestrictedAccountRoutes;
use App\Support\TermsOfService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// SCRUM-586 (the user's decision, 2027-01-01): someone signed in who hasn't agreed to the current Terms of service
// (TermsOfService) -- an account from before the terms, one an administrator created, or anyone after a new version --
// is asked once, on their next request: every page sends them to "We've published our Terms of service" (and back to
// where they were going once they agree); a JSON call gets a 403 the front end recognises. Refused by default, not route
// by route, as the suspension check.
//
// Never a lockout. Still open before agreeing (App\Support\RestrictedAccountRoutes): everything a suspended account may
// use -- urgent help above all, which is never held back by a form -- plus agreeing, taking a copy of your data, closing
// your account, and a counsellor answering urgent help (being rung on their own channel included).
class RequireTermsAcceptance
{
    public const CODE = 'terms_not_accepted';

    public function handle(Request $request, Closure $next): Response
    {
        // As EnsureAccountIsNotSuspended: the api group runs before auth:sanctum, so a token caller isn't on the session
        // guard yet.
        $user = $request->user() ?? $request->user('sanctum');

        if (! TermsOfService::pendingFor($user)
            || $request->routeIs(...RestrictedAccountRoutes::SUSPENDED, ...RestrictedAccountRoutes::TERMS_PENDING)
            || RestrictedAccountRoutes::isHelpChannelAuth($request)
            || RestrictedAccountRoutes::isCounsellorChannelAuth($request)) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'Please agree to the Terms of service to go on.',
                'code' => self::CODE,
            ], 403);
        }

        // Back where they were going once they agree -- a page, never a form's submission.
        if ($request->isMethod('GET')) {
            redirect()->setIntendedUrl($request->fullUrl());
        }

        return redirect()->route('terms.accept.show');
    }
}
