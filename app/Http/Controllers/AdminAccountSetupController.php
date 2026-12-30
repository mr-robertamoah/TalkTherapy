<?php

namespace App\Http\Controllers;

use App\DTOs\AdminAccountSetupDTO;
use App\Http\Requests\AdminAddCounsellorRequest;
use App\Http\Requests\AdminCreateUserRequest;
use App\Http\Requests\AdminLinkGuardianRequest;
use App\Http\Requests\AdminVerifyCounsellorRequest;
use App\Http\Requests\ManageAccountSetupRequest;
use App\Http\Resources\AdminCounsellorResource;
use App\Http\Resources\AdminGuardianshipResource;
use App\Http\Resources\AdminUserResource;
use App\Models\Counsellor;
use App\Services\AdminAccountSetupService;
use App\Services\UserService;
use Illuminate\Validation\ValidationException;
use Throwable;

// SCRUM-573: a super administrator's account-setup tools (AdminAccountSetupService). SCRUM-574: create an adult's
// account (they get an invite to set their own password) and send an account's invite again. Answers JSON with the
// account as the admin users list shows it.
class AdminAccountSetupController extends Controller
{
    public function storeUser(AdminCreateUserRequest $request)
    {
        try {
            $user = AdminAccountSetupService::new()->createUser($this->dto($request), $request->values());

            return $this->successResponse($request, ['user' => new AdminUserResource(UserService::forAdminRow($user->fresh()))]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function resendInvite(ManageAccountSetupRequest $request, int $userId)
    {
        try {
            $user = AdminAccountSetupService::new()->resendInvite($this->dto($request, $userId));

            return $this->successResponse($request, ['user' => new AdminUserResource(UserService::forAdminRow($user->fresh()))]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // ---- SCRUM-576 (SCRUM-573 M3): "Add counsellor" and "Verify now" -- answers with the counsellor as the admin
    // counsellors list shows them.

    public function storeCounsellor(AdminAddCounsellorRequest $request)
    {
        try {
            $counsellor = AdminAccountSetupService::new()->addCounsellor(
                $this->dto($request),
                $request->isNewPerson() ? $request->values() : null,
                $request->isNewPerson() ? null : (int) $request->validated('userId'),
                $request->counsellorValues(),
            );

            return $this->successResponse($request, ['counsellor' => $this->counsellorRow($counsellor)]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function verifyCounsellor(AdminVerifyCounsellorRequest $request, int $counsellorId)
    {
        try {
            $counsellor = AdminAccountSetupService::new()->verifyCounsellor($this->dto($request), $counsellorId, $request->reason(), $request->liftRevocation());

            return $this->successResponse($request, ['counsellor' => $this->counsellorRow($counsellor)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    private function counsellorRow(Counsellor $counsellor): AdminCounsellorResource
    {
        return new AdminCounsellorResource($counsellor->fresh(['user', 'avatarFile', 'profession']));
    }

    // ---- end SCRUM-576

    // SCRUM-577 (SCRUM-573 M4): link a guardian to a child (either an existing account or a new one); answers with the
    // guardianship as the Guardianships list shows it.
    public function storeGuardianship(AdminLinkGuardianRequest $request)
    {
        try {
            $guardianship = AdminAccountSetupService::new()->linkGuardian($this->dto($request), $request->values());

            return $this->successResponse($request, ['guardianship' => new AdminGuardianshipResource(AdminGuardianshipResource::load($guardianship))]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    private function dto($request, ?int $userId = null): AdminAccountSetupDTO
    {
        return AdminAccountSetupDTO::new()->fromArray(['user' => $request->user(), 'subjectUserId' => $userId]);
    }
}
