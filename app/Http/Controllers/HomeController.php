<?php

namespace App\Http\Controllers;

use App\Actions\Guardianship\GetGuardianPaymentAskStateAction;
use App\Actions\Recognition\GetVisibleRecognitionsAction;
use App\Actions\User\GetCounsellorCreationStepOfUserAction;
use App\Http\Resources\PostResource;
use App\Http\Resources\RecognisedCounsellorResource;
use App\Http\Resources\TherapyMiniResource;
use App\Models\GroupTherapy;
use App\Models\Post;
use App\Models\Therapy;
use App\Services\GroupTherapyService;
use App\Services\TherapyService;
use App\Support\SimulatedPayments;
use Illuminate\Http\Request;
use Inertia\Inertia;

class HomeController extends Controller
{
    public function goHome(Request $request)
    {
        $message = session('message');
        // SCRUM-221/TT-7.5a: a payment-required redirect (TherapyController::redirectForPaymentRequired)
        // gets its own dedicated, non-alarming banner (built below from this same $message) instead
        // of the generic red "failed" toast every other exception's flashed message triggers.
        $paymentRequired = session()->has('paymentRequired');

        $page = Inertia::render('Home', [
            'counsellorCreationStep' => GetCounsellorCreationStepOfUserAction::new()->execute($request->user()),
            'recentTherapies' => TherapyMiniResource::collection(TherapyService::new()->getRecentTherapies($request->user())),
            'recentGroupTherapies' => TherapyMiniResource::collection(GroupTherapyService::new()->getRecentGroupTherapies($request->user())),
            // TT-7.11f/SCRUM-476: the latest month's Counsellors of the month, as this viewer may see them (guests too --
            // this is the public showcase), with no star count. A plain array (resolve()), the same shape for everyone.
            // SCRUM-483: the older "Leading Counsellors (current month)" row is gone -- this showcase replaced it.
            'recognisedCounsellors' => RecognisedCounsellorResource::collection(GetVisibleRecognitionsAction::new()->execute($request->user()))->resolve($request),
            'post' => session()->has('postId') ? new PostResource(Post::find(session('postId'))) : null,
            'alert' => session()->has('alert') ? session('alert') : null,
            'paymentRequired' => $paymentRequired,
            'paymentRequiredTherapyId' => session('paymentRequiredTherapyId'),
            // TT-7.5b-b2/SCRUM-266: GroupTherapyController::redirectForPaymentRequired() flashes
            // this sibling key (a GroupTherapy id is never the same id-space as a Therapy id, so
            // it can't reuse paymentRequiredTherapyId without the banner linking to the wrong
            // resource). The banner's actual GroupTherapy-aware link/wording is TT-7.5b-b5's job;
            // this only keeps the flashed value from being silently dropped before then.
            'paymentRequiredGroupTherapyId' => session('paymentRequiredGroupTherapyId'),
            'paymentRequiredMessage' => $paymentRequired ? $message : null,
            // SCRUM-564 (SCRUM-561): the banner's button reads "Continue" when that payment would be simulated.
            'paymentRequiredSimulated' => $paymentRequired && $this->paymentRequiredIsSimulated(),
            // SCRUM-624 (SCRUM-593 M6): the banner's "Ask a guardian to pay" -- null unless they have a guardian to ask.
            'paymentRequiredGuardianAsk' => $paymentRequired ? GetGuardianPaymentAskStateAction::new()->execute($request->user()) : null,
        ]);

        if ($message && ! $paymentRequired) {
            $page->with('errorMessage', $message);
        }

        return $page;
    }

    // The payable the payment-required redirect flashed (TherapyController / GroupTherapyController), as the checkout
    // would decide (SimulatedPayments::appliesTo()).
    private function paymentRequiredIsSimulated(): bool
    {
        $payable = match (true) {
            session()->has('paymentRequiredTherapyId') => Therapy::find(session('paymentRequiredTherapyId')),
            session()->has('paymentRequiredGroupTherapyId') => GroupTherapy::find(session('paymentRequiredGroupTherapyId')),
            default => null,
        };

        return $payable ? SimulatedPayments::appliesTo($payable) : false;
    }
}
