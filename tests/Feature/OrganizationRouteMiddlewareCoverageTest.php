<?php

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

// SCRUM-600 (ratchet): every organisation route carries the `organizations` middleware, so switching ORGANIZATIONS_ENABLED
// off makes all of them a 404. An organisation route is one whose name or path mentions organisations, or whose
// controller is an organisation one (e.g. requests.compensation_counter_offer). A new one fails here until it is behind
// the middleware.

function ormcIsOrganizationRoute(Route $route): bool
{
    $controller = is_string($route->getAction('controller')) ? class_basename(explode('@', $route->getAction('controller'))[0]) : '';

    return str_contains((string) $route->getName(), 'organization')
        || str_contains($route->uri(), 'organization')
        || str_contains($controller, 'Organization');
}

test('every organisation route carries the organizations middleware', function () {
    $routes = collect(RouteFacade::getRoutes()->getRoutes())->filter(fn (Route $route) => ormcIsOrganizationRoute($route));

    // A sanity floor: the check must actually find the organisation routes (there are over 40).
    expect($routes->count())->toBeGreaterThan(40);

    $missing = $routes
        ->reject(fn (Route $route) => in_array('organizations', $route->gatherMiddleware(), true))
        ->map(fn (Route $route) => ($route->getName() ?? '(unnamed)').' '.$route->uri())
        ->values()
        ->all();

    expect($missing)->toBe([]);
});

test('the revenue-share routes carry the organizations middleware as well as their own sub-flag', function () {
    $routes = collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => in_array('org_revenue_share', $route->gatherMiddleware(), true));

    expect($routes)->not->toBeEmpty();
    $routes->each(fn (Route $route) => expect($route->gatherMiddleware())->toContain('organizations'));
});
