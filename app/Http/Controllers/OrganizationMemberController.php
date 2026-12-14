<?php

namespace App\Http\Controllers;

use App\DTOs\EndOrganizationAffiliationDTO;
use App\DTOs\OrganizationDTO;
use App\DTOs\OrganizationMemberRequestDTO;
use App\Http\Requests\ChangeOrganizationMemberNameSharingRequest;
use App\Http\Requests\EndOrganizationAffiliationRequest;
use App\Http\Requests\InviteOrganizationMemberRequest;
use App\Http\Resources\MyOrganizationMembershipResource;
use App\Http\Resources\OrganizationMemberResource;
use App\Http\Resources\OrganizationRequestResource;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\OrganizationMemberRequestService;
use App\Services\OrganizationService;
use Illuminate\Http\Request;
use Throwable;

class OrganizationMemberController extends Controller
{
    // Admin-only (TT-6.6a) -- guarded by EnsureUserIsOrganizationAdminAction inside the service,
    // same as show()/update() on OrganizationController.
    public function index(Request $request)
    {
        try {
            $members = OrganizationService::new()->getOrganizationMembers(
                OrganizationDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                ])
            );

            return OrganizationMemberResource::collection($members);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // Deliberately does NOT return the invited user's full OrganizationRequestResource/
    // UserMiniResource (name/username/gender/country/dob) -- unlike a Counsellor profile, an
    // ordinary User isn't meant to be publicly/cross-org discoverable, and the inviting admin
    // already knows the id they supplied. Echoing it back would let any org admin enumerate
    // arbitrary users' PII (and create a persisted pending invite against them) simply by
    // guessing ids (security review finding, SCRUM-124).
    public function invite(InviteOrganizationMemberRequest $request)
    {
        try {
            $organizationRequest = OrganizationMemberRequestService::new()->inviteMember(
                OrganizationMemberRequestDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                    'member' => User::find($request->userId),
                ])
            );

            return response()->json(['request' => [
                'id' => $organizationRequest->id,
                'type' => $organizationRequest->type,
                'status' => $organizationRequest->status,
            ]]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-417: the applicant withdraws their own pending application.
    public function withdrawApplication(Request $request)
    {
        try {
            $application = OrganizationMemberRequestService::new()->withdrawApplication($request->user(), $request->route('requestId'));

            return $this->successResponse($request, ['request' => new OrganizationRequestResource($application)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function apply(Request $request)
    {
        try {
            $organizationRequest = OrganizationMemberRequestService::new()->applyAsMember(
                OrganizationMemberRequestDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                    'member' => $request->user(),
                ])
            );

            return response()->json(['request' => new OrganizationRequestResource($organizationRequest)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-519: an owner or admin ends a membership; the member is told.
    public function end(EndOrganizationAffiliationRequest $request)
    {
        try {
            $reason = trim((string) $request->validated('reason'));

            $membership = OrganizationService::new()->endMembership(
                EndOrganizationAffiliationDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organizationMember' => OrganizationMember::find($request->route('organizationMemberId')),
                    'reason' => $reason === '' ? null : $reason,
                ])
            );

            return $this->successResponse($request, ['member' => new OrganizationMemberResource($membership)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-535: a member turns on or off their organisation seeing their name on what it pays for (their own only).
    public function nameSharing(ChangeOrganizationMemberNameSharingRequest $request)
    {
        try {
            $membership = OrganizationService::new()->changeMemberNameSharing(
                $request->user(),
                OrganizationMember::find($request->route('organizationMemberId')),
                $request->boolean('share'),
            );

            return $this->successResponse($request, ['membership' => (new MyOrganizationMembershipResource($membership))->resolve($request)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
