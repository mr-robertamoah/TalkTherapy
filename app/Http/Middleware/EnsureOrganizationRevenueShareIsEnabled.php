<?php

namespace App\Http\Middleware;

use App\Support\OrganizationsFeature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// SCRUM-544 (P8-4): the organisation payout account routes are a plain 404 until PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED
// is on -- owners aren't asked for bank details before there is a revenue share to pay out. SCRUM-600: a sub-flag, on only
// while organisations are (OrganizationsFeature::revenueShareEnabled()).
class EnsureOrganizationRevenueShareIsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(OrganizationsFeature::revenueShareEnabled(), 404);

        return $next($request);
    }
}
