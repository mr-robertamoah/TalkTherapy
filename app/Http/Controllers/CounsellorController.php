<?php

namespace App\Http\Controllers;

use App\Actions\Counsellor\GetCounsellorAccountForProfileViewAction;
use App\Actions\Organization\GetCounsellorPractisesWithAction;
use App\Actions\Recognition\GetVisibleRecognitionsAction;
use App\Actions\User\GetCounsellorCreationStepOfUserAction;
use App\DTOs\CreateCounsellorDTO;
use App\DTOs\DeleteCounsellorDTO;
use App\DTOs\UpdateCounsellorDTO;
use App\DTOs\VerifyCounsellorDTO;
use App\Exceptions\CannotUpdateCounsellorException;
use App\Http\Requests\UpdateCounsellorRequest;
use App\Http\Requests\VerifyCounsellorRequest;
use App\Http\Resources\AssistanceRequestCounsellorResource;
use App\Http\Resources\CounsellorCardResource;
use App\Http\Resources\CounsellorMiniResource;
use App\Http\Resources\CounsellorResource;
use App\Models\Counsellor;
use App\Models\CounsellorRecognition;
use App\Services\CounsellorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Throwable;

class CounsellorController extends Controller
{
    // Every lookup below reads $request->route('counsellorId') rather than the magic
    // ->counsellorId property -- see the identical fix/rationale in SessionController
    // (SCRUM-116/SCRUM-130).
    public function verifyEmail(Request $request)
    {
        try {
            CounsellorService::new()->verifyEmail(
                UpdateCounsellorDTO::new()->fromArray([
                    'counsellor' => Counsellor::find($request->route('counsellorId')),
                    'request' => $request,
                ])
            );

            // SCRUM-522 review: the contact email's controls live on the settings page now.
            return redirect()->to(route('counsellor.settings', ['counsellorId' => $request->route('counsellorId')]).'#profile');
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return redirect()->to(route('counsellor.settings', ['counsellorId' => $request->route('counsellorId')]).'#profile')->withErrors(['alert' => $message]);
        }
    }

    public function getRandomCounsellors(Request $request)
    {
        try {
            $counsellors = CounsellorService::new()->getRandomCounsellors($request->user(), $request->query('seed'));

            return CounsellorCardResource::collection($counsellors);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    public function getCounsellors(Request $request)
    {
        try {
            $counsellors = CounsellorService::new()->getCounsellors($request->user(), $request->name);

            return CounsellorMiniResource::collection($counsellors);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    public function sendVerificationEmail(Request $request)
    {
        CounsellorService::new()->sendVerificationEmail(
            UpdateCounsellorDTO::new()->fromArray([
                'counsellor' => Counsellor::find($request->route('counsellorId')),
                'user' => $request->user(),
            ])
        );

        return redirect()->back()->with('message', 'verification email sent.');
    }

    public function createCounsellor(Request $request)
    {
        try {
            $request->validate([
                'name' => ['nullable', 'string', 'max:255', Rule::requiredIf((bool) ! $request->user()->name)],
                'about' => ['nullable', 'string'],
            ]);

            $counsellor = CounsellorService::new()->createCounsellor(
                CreateCounsellorDTO::new()->fromArray([
                    'user' => $request->user(),
                    'name' => $request->name,
                    'about' => $request->about,
                ])
            );

            return response()->json([
                'status' => true,
                'counsellor' => new CounsellorMiniResource($counsellor),
            ]);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    public function show(Request $request)
    {
        try {
            $counsellor = GetCounsellorAccountForProfileViewAction::new()->execute($request->route('counsellorId'));

            // SCRUM-522 (UI-13): verification moved to the settings page. A reminder email sent before then links
            // here with ?verify=1 -- its counsellor (or, signed out, the sign-in that comes back to it) lands on the
            // settings page's verification section instead. Anyone else just sees the profile.
            if ($request->has('verify') && (! $request->user() || $counsellor->user->is($request->user()))) {
                return Redirect::to(route('counsellor.settings', ['counsellorId' => $counsellor->id, 'verify' => 1]).'#verification');
            }

            $counsellorResource = new CounsellorResource($counsellor);

            $counsellorResource->withoutWrapping();

            $shareable = $counsellor->isVerified() && ! $counsellor->isSuspended();

            $data = [
                'counsellor' => $counsellorResource,
                'counsellorCreationStep' => GetCounsellorCreationStepOfUserAction::new()->execute($counsellor->user),
                // SCRUM-359: offered to nobody while suspended -- the profile says so, never why.
                'counsellorUnavailable' => $counsellor->isSuspended(),
                // SCRUM-51: the profile is offered for sharing only while it's one to recommend.
                'shareable' => $shareable,
                // TT-7.11f/SCRUM-476: "Counsellor of the month, <Month Year>" for each recognition this viewer may see.
                'recognitionBadges' => GetVisibleRecognitionsAction::new()->execute($request->user(), $counsellor)
                    ->map(fn (CounsellorRecognition $recognition) => $recognition->monthLabel())
                    ->values()
                    ->all(),
                // SCRUM-547 (P8-7): "Practises with {organisation}" while a revenue-share agreement is active -- the
                // organisation's display name only, never the terms. Only on a profile that is one to recommend (the
                // same condition as `shareable`, security review); a therapy's payment section still says it.
                'practisesWithOrganization' => $shareable
                    ? GetCounsellorPractisesWithAction::new()->execute($counsellor)
                    : null,
            ];

            if ($counsellor->user->is($request->user())) {
                $data = array_merge($data, CounsellorService::new()->getCounsellorData($counsellor));
            }

            $page = Inertia::render('Profile/Counsellor/Show', $data);

            $message = session('message');

            if ($message) {
                $page->with('message', $message);
            }

            return $page;
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::route('home')->with('message', $message);
        }
    }

    // SCRUM-522 (UI-13): the counsellor's own settings -- profile and pricing, verification, payouts, account.
    public function settings(Request $request)
    {
        try {
            $data = CounsellorService::new()->getCounsellorSettingsData($request->user(), $request->route('counsellorId'));
        } catch (CannotUpdateCounsellorException $exception) {
            abort($exception->getCode(), $exception->getMessage());
        }

        $counsellorResource = new CounsellorResource($data['counsellor']);
        $counsellorResource->withoutWrapping();

        return Inertia::render('Profile/Counsellor/Settings', [
            ...$data,
            'counsellor' => $counsellorResource,
        ]);
    }

    public function updateCounsellor(UpdateCounsellorRequest $request)
    {
        try {
            CounsellorService::new()->updateCounsellor(
                UpdateCounsellorDTO::new()->fromArray([
                    'avatar' => $request->file('avatar'),
                    'cover' => $request->file('cover'),
                    'name' => $request->name,
                    'email' => $request->email,
                    'contactVisible' => $request->contactVisible,
                    'deleteCover' => $request->deleteCover,
                    'deleteAvatar' => $request->deleteAvatar,
                    'about' => $request->about,
                    'phone' => $request->phone,
                    'selectedCases' => $request->selectedCases,
                    'selectedLanguages' => $request->selectedLanguages,
                    'selectedReligions' => $request->selectedReligions,
                    'professionId' => $request->professionId,
                    'user' => $request->user(),
                    'counsellor' => Counsellor::find($request->route('counsellorId')),
                ])
            );

            return Redirect::back();
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::back()->withErrors(['alert' => $message]);
        }
    }

    // Self-service deletion -- requires re-confirming the current password, mirroring
    // ProfileController::destroy's equivalent full-account deletion (SCRUM-134). Admin-triggered
    // deletion is a separate endpoint (AdministratorController::deleteCounsellor) that doesn't
    // have the counsellor's password to check.
    public function deleteCounsellor(Request $request)
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        try {
            CounsellorService::new()->deleteCounsellor(
                DeleteCounsellorDTO::new()->fromArray([
                    'user' => $request->user(),
                    'counsellor' => Counsellor::find($request->route('counsellorId')),
                ])
            );

            return Redirect::route('profile.show');
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::back()->withErrors(['alert' => $message]);
        }
    }

    public function getRequestCounsellors(Request $request)
    {
        return AssistanceRequestCounsellorResource::collection(
            CounsellorService::new()->getCounsellors($request->user(), $request->name, requestableOnly: true)
        );
    }

    public function verifyCounsellor(VerifyCounsellorRequest $request)
    {
        try {
            CounsellorService::new()->verifyCounsellor(
                VerifyCounsellorDTO::new()->fromArray([
                    'licenseFile' => $request->file('licenseFile'),
                    'nationalIdFile' => $request->file('nationalIdFile'),
                    'licenseNumber' => $request->licenseNumber,
                    'nationalIdNumber' => $request->nationalIdNumber,
                    'licensingAuthorityId' => $request->licensingAuthorityId,
                    'user' => $request->user(),
                    'counsellor' => Counsellor::find($request->route('counsellorId')),
                ])
            );

            // SCRUM-380: JSON for a script; the Inertia form (Profile/Counsellor/Settings) still gets the redirect.
            return $this->successResponse($request, ['status' => true], Redirect::back());
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
