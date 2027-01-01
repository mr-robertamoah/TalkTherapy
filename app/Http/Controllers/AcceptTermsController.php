<?php

namespace App\Http\Controllers;

use App\Support\TermsOfService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

// SCRUM-586: "We've published our Terms of service" -- where RequireTermsAcceptance sends someone signed in who hasn't
// agreed to the current version. Agreeing records it (TermsOfService::record) and goes on to where they were going.
class AcceptTermsController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if (TermsOfService::acceptedBy($user)) {
            return redirect()->intended(route('home'));
        }

        return Inertia::render('AcceptTerms', [
            'version' => TermsOfService::version(),
            'effectiveOn' => TermsOfService::effectiveOn(),
            // Agreed to an earlier version: "We've updated" rather than "We've published".
            'updated' => $user->termsAcceptances()->exists(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['agree' => ['accepted']], ['agree.accepted' => __('auth_pages.accept_terms.required')]);

        TermsOfService::record($request->user());

        return redirect()->intended(route('home'));
    }
}
