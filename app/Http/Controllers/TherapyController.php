<?php

namespace App\Http\Controllers;

use App\Actions\Guardianship\GetGuardianPaymentAskStateAction;
use App\Actions\Organization\GetCounsellorPractisesWithAction;
use App\Actions\Recording\ListSessionRecordingsAction;
use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Actions\Therapy\DeclineTherapyOrganizationCoverAction;
use App\Actions\Therapy\GetTherapiesOpenToOffersAction;
use App\Actions\Therapy\ResolveTherapyCardStateAction;
use App\DTOs\AssistTherapyDTO;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GetTherapyDTO;
use App\Enums\TherapyPaymentTypeEnum;
use App\Exceptions\PaymentRequiredException;
use App\Http\Requests\CreateTherapyRequest;
use App\Http\Requests\TherapyAssistanceRequest;
use App\Http\Requests\UpdateTherapyRequest;
use App\Http\Resources\PublicTherapyResource;
use App\Http\Resources\RequestResource;
use App\Http\Resources\SessionResource;
use App\Http\Resources\TherapyMiniResource;
use App\Http\Resources\TherapyOfferPreviewResource;
use App\Http\Resources\TherapyResource;
use App\Http\Resources\TherapyTopicResource;
use App\Models\Counsellor;
use App\Models\Therapy;
use App\Services\TherapyService;
use App\Support\AdminAuthority;
use App\Support\FailureResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

class TherapyController extends Controller
{
    public function getRandomTherapies(Request $request)
    {
        try {
            $therapies = TherapyService::new()->getRandomTherapies($request->user(), $request->query('seed'));

            return TherapyMiniResource::collection($therapies);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    public function getPublicTherapies(Request $request)
    {
        try {
            $therapies = TherapyService::new()->getPublicTherapies($request->user(), $request->query('seed'));

            return PublicTherapyResource::collection($therapies);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    public function getUserTherapies(Request $request)
    {
        try {
            $therapies = TherapyService::new()->getUserTherapies($request->user());

            return TherapyMiniResource::collection($therapies);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function getWardTherapies(Request $request)
    {
        try {
            $therapies = TherapyService::new()->getWardTherapies($request->user());

            return TherapyMiniResource::collection($therapies);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function getCounsellorTherapies(Request $request)
    {
        try {
            $therapies = TherapyService::new()->getCounsellorTherapies($request->user());

            return TherapyMiniResource::collection($therapies);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function createTherapy(CreateTherapyRequest $request)
    {
        try {
            $therapy = TherapyService::new()->createTherapy(
                CreateTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'counsellor' => Counsellor::find($request->counsellorId),
                    'name' => $request->name,
                    'backgroundStory' => $request->backgroundStory,
                    'per' => $request->per,
                    'currency' => $request->currency,
                    'amount' => $request->amount ? (float) $request->amount : null,
                    'inPersonAmount' => $request->inPersonAmount ? (float) $request->inPersonAmount : null,
                    'allowInPerson' => $request->allowInPerson,
                    'anonymous' => $request->anonymous,
                    'public' => $request->public,
                    'sessionType' => $request->sessionType,
                    'paymentType' => $request->paymentType,
                    'maxSessions' => $request->maxSessions,
                    'cases' => $request->cases,
                    'strictPaymentGate' => $request->strictPaymentGate,
                    'openToOffers' => $request->openToOffers,
                    'offersShowStory' => $request->offersShowStory,
                ])
            );

            return response()->json([
                'status' => true,
                'therapy' => new TherapyMiniResource($therapy),
            ]);
        } catch (Throwable $th) {
            return FailureResponse::json($th);
        }
    }

    // Every lookup below reads $request->route(...) rather than the magic ->therapyId property
    // -- see the identical fix/rationale in SessionController (SCRUM-116).
    // SCRUM-379: update/strict-gate/end/delete are reached both by Inertia forms (web routes -- they
    // expect the redirect, and read a failure from errors.alert) and by JSON callers (api.therapies.*).
    // successResponse()/failureResponse() give each its own answer.
    public function updateTherapy(UpdateTherapyRequest $request)
    {
        try {
            $therapy = TherapyService::new()->updateTherapy(
                CreateTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'therapy' => Therapy::find($request->route('therapyId')),
                    'name' => $request->name,
                    'backgroundStory' => $request->backgroundStory,
                    'per' => $request->per,
                    'currency' => $request->currency,
                    'amount' => $request->amount ? (float) $request->amount : null,
                    'inPersonAmount' => $request->inPersonAmount ? (float) $request->inPersonAmount : null,
                    'public' => $request->public,
                    'allowInPerson' => $request->allowInPerson,
                    'anonymous' => $request->anonymous,
                    'sessionType' => $request->sessionType,
                    'paymentType' => $request->paymentType,
                    'maxSessions' => $request->maxSessions,
                    'cases' => $request->cases,
                    'strictPaymentGate' => $request->strictPaymentGate,
                    'openToOffers' => $request->openToOffers,
                    'offersShowStory' => $request->offersShowStory,
                ])
            );

            return $this->successResponse($request, ['status' => true, 'therapy' => new TherapyMiniResource($therapy)], Redirect::back());
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-221/TT-7.5a: see the route comment -- deliberately separate from updateTherapy()
    // above so the assigned counsellor (who cannot pass EnsureCanUpdateTherapyAction for an
    // ordinarily client-created therapy) can still reach EnsureCanSetStrictPaymentGateAction's
    // own, self-contained authorization check.
    public function updateStrictPaymentGate(Request $request)
    {
        $request->validate(['strictPaymentGate' => ['required', 'boolean']]);

        try {
            TherapyService::new()->updateStrictPaymentGate(
                CreateTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'therapy' => Therapy::find($request->route('therapyId')),
                    'strictPaymentGate' => $request->boolean('strictPaymentGate'),
                ])
            );

            return $this->successResponse($request, ['status' => true], Redirect::back());
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-616: "I'll pay for this therapy myself" -- the client turns their organisation's retainer cover down for it, for
    // good (DeclineTherapyOrganizationCoverAction).
    public function declineOrganizationCover(Request $request)
    {
        try {
            DeclineTherapyOrganizationCoverAction::new()->execute(Therapy::find($request->route('therapyId')), $request->user());

            return $this->successResponse($request, ['status' => true], Redirect::back()->with('successAlert', __('therapy.org_cover.opt_out.saved')));
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-500 (TT-4.43b): a guardian's off switch for "open to offers" and "show the story" (review L5). `declined` --
    // each value sent must be false, so a guardian can never turn either on (the service only ever writes false too). It
    // also stops the minor turning them back on (review D6) until allowOffersAsGuardian().
    public function closeToOffersAsGuardian(Request $request)
    {
        // One of the two, and each one sent must be false.
        $request->validate([
            'openToOffers' => ['required_without:offersShowStory', ...($request->has('openToOffers') ? ['declined'] : [])],
            'offersShowStory' => ['required_without:openToOffers', ...($request->has('offersShowStory') ? ['declined'] : [])],
        ]);

        try {
            TherapyService::new()->closeToOffersAsGuardian(
                CreateTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'therapy' => Therapy::find($request->route('therapyId')),
                    'openToOffers' => $request->has('openToOffers') ? false : null,
                    'offersShowStory' => $request->has('offersShowStory') ? false : null,
                ])
            );

            return $this->successResponse($request, ['status' => true], Redirect::back());
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-500 (review D6): the guardian lifts their block, so the minor may turn offers on again. Turns nothing on.
    public function allowOffersAsGuardian(Request $request)
    {
        try {
            TherapyService::new()->allowOffersAsGuardian(
                CreateTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'therapy' => Therapy::find($request->route('therapyId')),
                ])
            );

            return $this->successResponse($request, ['status' => true], Redirect::back());
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function deleteTherapy(Request $request)
    {
        try {
            TherapyService::new()->deleteTherapy($dto = CreateTherapyDTO::new()->fromArray([
                'user' => $request->user(),
                'therapy' => Therapy::find($request->route('therapyId')),
                // SCRUM-491: only an administrator's counts (DeleteTherapyAction).
                'deleteRecordingsNow' => $request->boolean('deleteRecordingsNow'),
            ]));

            // SCRUM-491 (security review M3/L1): tell them when some recordings are retained -- neutrally, without
            // naming a complaint or promising a date.
            $kept = $dto->recordingsKeptForComplaint ? __('therapy.recordings.kept_after_delete') : null;

            return $this->successResponse(
                $request,
                ['status' => true, ...($kept ? ['recordingsKeptMessage' => $kept] : [])],
                // Flashed for the page they land on (home); the therapy page they left can't show it.
                Redirect::route('home')->with('successAlert', $kept ?? __('therapy.delete.done')),
            );
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function endTherapy(Request $request)
    {
        try {
            TherapyService::new()->endTherapy(
                CreateTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'therapy' => Therapy::find($request->route('therapyId')),
                ])
            );

            return $this->successResponse($request, ['status' => true], Redirect::back());
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function getTherapy(Request $request)
    {
        try {
            $page = TherapyService::new()->getTherapyPage(
                GetTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'therapy' => Therapy::find($request->route('therapyId')),
                    // SCRUM-501 review: the preview is for the page only; api.therapies.get (same action) needs full access.
                    'allowPreview' => ! $request->is('api/*'),
                ])
            );
            $therapy = $page['therapy'];

            // SCRUM-501 (TT-4.43c): a counsellor who may offer on a private therapy open to offers sees only what
            // TherapyOfferPreviewResource allows -- with the card's button and the preferences label, and nothing else.
            if ($page['preview']) {
                $counsellor = $request->user()->counsellor;
                ResolveTherapyCardStateAction::new()->execute(collect([$therapy->load('cases')]), $request->user());
                GetTherapiesOpenToOffersAction::new()->rankOne($therapy, $counsellor);

                return Inertia::render('Therapy/Index', [
                    'therapy' => new TherapyOfferPreviewResource($therapy),
                    'preview' => $page['preview'],
                ]);
            }

            // SCRUM-33: a quick help chat has its own page.
            if ($therapy->isHelpChat() && $therapy->helpRequest) {
                return redirect()->route('help.chat', ['helpRequest' => $therapy->helpRequest->id]);
            }

            $pendingRequest = $therapy->pendingRequestFor($request->user()?->counsellor);
            // SCRUM-602 (security review): only for its people, an administrator overseeing it and an active guardian of its
            // minor client (as before) -- the proposal names the client and carries its time and place.
            $viewer = $request->user();
            $pendingSessionScheduleProposal = $viewer && ($therapy->isParticipant($viewer) || AdminAuthority::over($viewer, $therapy) || $therapy->isGuardianOfItsMinorClient($viewer))
                ? $therapy->pendingSessionScheduleProposal()
                : null;

            return Inertia::render('Therapy/Index', [
                'therapy' => new TherapyResource($therapy),
                'session' => session('session'),
                'transactionStatus' => session('transactionStatus'),
                'pendingRequest' => $pendingRequest ? new RequestResource($pendingRequest) : null,
                'pendingSessionScheduleProposal' => $pendingSessionScheduleProposal ? new RequestResource($pendingSessionScheduleProposal) : null,
                // SCRUM-547 (P8-7): "{counsellor} practises with {organisation}" in the payment section -- names only.
                // A closure, so a partial reload (`only: ['therapy']`) doesn't resolve terms again (review).
                'practisesWith' => fn () => $therapy->payment_type === TherapyPaymentTypeEnum::paid->value
                    ? GetCounsellorPractisesWithAction::new()->forPayable($therapy)
                    : [],
                // SCRUM-624 (SCRUM-593 M6): the ward's "Ask a guardian to pay" -- null unless they have a guardian to ask.
                'guardianPayAsk' => fn () => $viewer && $therapy->isUser($viewer) ? GetGuardianPaymentAskStateAction::new()->execute($viewer) : null,
                // SCRUM-491 (security review M1): the delete dialog's "recordings now" box -- only for an administrator
                // the therapy doesn't involve in oversight (DeleteTherapyAction ignores it from anyone else).
                'canDeleteRecordingsNow' => $request->user() !== null && AdminAuthority::over($request->user(), $therapy),
                // SCRUM-493 (TT-3.4f): the session recordings this person may play (empty for anyone else).
                'sessionRecordings' => ListSessionRecordingsAction::new()->forTherapy($therapy, $request->user()),
                // TT-7.7e/SCRUM-253 (reviewer finding): nested-eager-load successfulRefund too --
                // SessionResource's refundStatus field reads it for every individual-Therapy
                // session in this bulk render (GroupTherapy sessions never touch it, so
                // GroupTherapyController's own identical query doesn't need this).
                // SCRUM-368: each session's `for` is this therapy -- set, not queried per session.
                // SCRUM-601: sessions and topics the strict payment gate keeps from this viewer show no name, topic or case.
                'recentSessions' => SessionResource::collection(GetGatedSessionIdsForViewerAction::new()->mark($therapy, $request->user(), $therapy->sessions()->with('latestTransaction.successfulRefund')->latest()->take(5)->get()->each->setRelation('for', $therapy))),
                'recentTopics' => TherapyTopicResource::collection(GetGatedSessionIdsForViewerAction::new()->filterTopics($therapy->topics(), $therapy, $request->user())->latest()->take(5)->get()),
            ]);
        } catch (PaymentRequiredException $th) {
            return $this->redirectForPaymentRequired($th, $request);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::route('home')->with('message', $message);
        }
    }

    public function chat(Request $request)
    {
        try {
            $therapy = TherapyService::new()->getTherapy(
                GetTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'therapy' => Therapy::find($request->route('therapyId')),
                ])
            );

            // SCRUM-33: a quick help chat has its own page (only its two participants get this far).
            if ($therapy->isHelpChat() && $therapy->helpRequest) {
                return redirect()->route('help.chat', ['helpRequest' => $therapy->helpRequest->id]);
            }

            return Inertia::render('Therapy/Chat', [
                'therapy' => new TherapyResource($therapy),
            ]);
        } catch (PaymentRequiredException $th) {
            // SCRUM-219/TT-7.5a: chat() is reached through the same EnsureUserHasAccessToTherapyAction
            // as getTherapy() above, so it can throw this exact exception too -- keep both entry
            // points consistent rather than letting this one fall through to the generic message.
            return $this->redirectForPaymentRequired($th, $request);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::route('home')->with('message', $message);
        }
    }

    // SCRUM-219/TT-7.5a: distinct from the generic access-denied catch in both callers above --
    // flags a recoverable "pay to continue" state (not a hard access denial) via a distinguishable
    // flash key, rather than a plain message a blocked client has no way to act on. The actual
    // "resume payment from here" UI is SCRUM-221's job; this only keeps the information needed
    // for it flowing through, matching TT-7.4a's transactionStatus flash-prop precedent.
    private function redirectForPaymentRequired(PaymentRequiredException $th, Request $request)
    {
        return Redirect::route('home')
            ->with('message', $th->getMessage())
            ->with('paymentRequired', true)
            ->with('paymentRequiredTherapyId', $request->route('therapyId'));
    }

    public function sendAssistanceRequest(TherapyAssistanceRequest $request)
    {
        try {
            TherapyService::new()->sendAssistanceRequest(
                AssistTherapyDTO::new()->fromArray([
                    'user' => $request->user(),
                    'counsellors' => Counsellor::findMany($request->counsellorIds),
                    'therapy' => Therapy::find($request->route('therapyId')),
                ])
            );

            return response()->json([
                'status' => true,
            ]);
        } catch (Throwable $th) {
            return FailureResponse::json($th);
        }
    }

    public function show()
    {
        return Inertia::render('Therapy/Show');
    }
}
