<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// SCRUM-533: a response no browser or proxy may keep -- every one, errors and refusals included (Laravel's own
// `cache.headers` leaves a non-2xx response alone). For JSON that carries money: the reconciliation lists.
class NoStore
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
