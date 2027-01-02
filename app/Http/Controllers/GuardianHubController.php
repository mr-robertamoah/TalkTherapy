<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\RequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;

// SCRUM-524: the guardian hub -- one page for what a guardian does: the requests waiting on their answer as a guardian
// (RequestService::guardianApprovals), their wards' therapies and their guardianships (both loaded by the page from the
// existing ward and guardianship endpoints, so a guardian sees exactly what they saw before, no more). Only the
// signed-in person's own; adults only, like being a guardian (SCRUM-441) -- anyone else is sent home.
class GuardianHubController extends Controller
{
    public const APPROVALS_SHOWN = 10;

    public const NOT_AN_ADULT = 'Only adults can be guardians.';

    public function __invoke(Request $request)
    {
        $user = $request->user();

        if (! $user->isAdult()) {
            return Redirect::route('home')->withErrors(['alert' => self::NOT_AN_ADULT]);
        }

        return Inertia::render('Guardian/Wards', [
            'approvals' => RequestService::new()->guardianApprovals($user, self::APPROVALS_SHOWN),
            'payingWards' => $this->payingWards($user),
            // SCRUM-622: how a payment made from here went (TransactionController::callback sends the guardian back here).
            'transactionStatus' => session('transactionStatus'),
        ]);
    }

    // SCRUM-622 (SCRUM-593 M4): the wards this guardian may pay for -- those they are a guardian that counts of while the
    // ward is a minor (User::scopeWhereMinorWardOf) -- each with a "Pay for <first name>" section whose cards the page
    // loads from guardian.wards.payables. Only the id and first name.
    private function payingWards(User $guardian): array
    {
        return User::query()
            ->whereMinorWardOf($guardian)
            ->orderBy('firstName')
            ->orderBy('id')
            ->get(['id', 'firstName'])
            ->map(fn (User $ward) => ['id' => $ward->id, 'firstName' => $ward->firstName])
            ->all();
    }
}
