<?php

namespace App\Http\Middleware;

use App\Support\OrganizationsFeature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// SCRUM-600: every organisation route is a plain 404 while ORGANIZATIONS_ENABLED is off (OrganizationsFeature).
// OrganizationRouteMiddlewareCoverageTest keeps every organisation route behind it.
class EnsureOrganizationsAreEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(OrganizationsFeature::enabled(), 404);

        return $next($request);
    }
}
