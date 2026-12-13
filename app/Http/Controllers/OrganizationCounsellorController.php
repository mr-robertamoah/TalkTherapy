<?php

namespace App\Http\Controllers;

use App\DTOs\EndOrganizationAffiliationDTO;
use App\DTOs\OrganizationCounsellorRequestDTO;
use App\DTOs\OrganizationDTO;
use App\Http\Requests\EndOrganizationAffiliationRequest;
use App\Http\Requests\InviteOrganizationCounsellorRequest;
use App\Http\Resources\OrganizationCounsellorResource;
use App\Http\Resources\OrganizationRequestResource;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Services\OrganizationCounsellorRequestService;
use App\Services\OrganizationService;
use Illuminate\Http\Request;
use Throwable;

class OrganizationCounsellorController extends Controller
{
    // Admin-only (TT-6.6a) -- guarded by EnsureUserIsOrganizationAdminAction inside the service,
    // same as show()/update() on OrganizationController.
    public function index(Request $request)
    {
        try {
            $counsellors = OrganizationService::new()->getOrganizationCounsellors(
                OrganizationDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                ])
            );

            return OrganizationCounsellorResource::collection($counsellors);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function invite(InviteOrganizationCounsellorRequest $request)
    {
        try {
            $organizationRequest = OrganizationCounsellorRequestService::new()->inviteCounsellor(
                OrganizationCounsellorRequestDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                    'counsellor' => Counsellor::find($request->counsellorId),
                ])
            );

            return response()->json(['request' => new OrganizationRequestResource($organizationRequest)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function apply(Request $request)
    {
        try {
            $organizationRequest = OrganizationCounsellorRequestService::new()->applyAsCounsellor(
                OrganizationCounsellorRequestDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                    'counsellor' => $request->user()?->counsellor,
                ])
            );

            return response()->json(['request' => new OrganizationRequestResource($organizationRequest)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-519: an owner or admin ends a counsellor's affiliation; the counsellor is told.
    public function end(EndOrganizationAffiliationRequest $request)
    {
        try {
            $reason = trim((string) $request->validated('reason'));

            $affiliation = OrganizationService::new()->endCounsellorAffiliation(
                EndOrganizationAffiliationDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organizationCounsellor' => OrganizationCounsellor::find($request->route('organizationCounsellorId')),
                    'reason' => $reason === '' ? null : $reason,
                ])
            );

            return $this->successResponse($request, ['counsellor' => new OrganizationCounsellorResource($affiliation)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
