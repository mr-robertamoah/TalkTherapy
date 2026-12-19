<?php

namespace App\Http\Controllers;

use App\DTOs\GetOrganizationDirectoryDTO;
use App\DTOs\OrganizationDTO;
use App\Http\Requests\CreateOrganizationRequest;
use App\Http\Requests\UpdateOrganizationRequest;
use App\Http\Resources\MyAdministeredOrganizationResource;
use App\Http\Resources\MyOrganizationCounsellorAffiliationResource;
use App\Http\Resources\MyOrganizationMembershipResource;
use App\Http\Resources\OrganizationAdminResource;
use App\Http\Resources\OrganizationCounsellorResource;
use App\Http\Resources\OrganizationDirectoryResource;
use App\Http\Resources\OrganizationMemberResource;
use App\Http\Resources\OrganizationRequestResource;
use App\Http\Resources\OrganizationResource;
use App\Http\Resources\RequestResource;
use App\Models\Organization;
use App\Services\OrganizationPayoutAccountService;
use App\Services\OrganizationPayoutService;
use App\Services\OrganizationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

class OrganizationController extends Controller
{
    // Any authenticated user, not just an org's own admins -- this is how a counsellor/member
    // discovers an org to apply to (TT-6.6c). Verified-only, curated field set: see
    // OrganizationDirectoryResource and GetOrganizationDirectoryAction's own comments.
    public function index(Request $request)
    {
        // SCRUM-520: ?search= narrows the browse lists by name. Outside the try, so a too-long one is the field's own
        // 422, not a generic failure.
        $validated = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = trim((string) ($validated['search'] ?? ''));

        try {
            $organizations = OrganizationService::new()->getOrganizationDirectory(
                GetOrganizationDirectoryDTO::new()->fromArray([
                    'isProvider' => $request->has('isProvider') ? $request->boolean('isProvider') : null,
                    'isConsumer' => $request->has('isConsumer') ? $request->boolean('isConsumer') : null,
                    'search' => $search === '' ? null : $search,
                ])
            );

            return OrganizationDirectoryResource::collection($organizations);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    public function store(CreateOrganizationRequest $request)
    {
        try {
            $organization = OrganizationService::new()->createOrganization(
                OrganizationDTO::new()->fromArray([
                    'user' => $request->user(),
                    'name' => $request->name,
                    'legalName' => $request->legalName,
                    'registrationNumber' => $request->registrationNumber,
                    'description' => $request->description,
                    'email' => $request->email,
                    'phone' => $request->phone,
                    'isProvider' => $request->boolean('isProvider'),
                    'isConsumer' => $request->boolean('isConsumer'),
                ])
            );

            // SCRUM-519: a page form lands on the new organisation's dashboard (its "Verification pending" note);
            // a script still gets the JSON.
            return $this->successResponse(
                $request,
                ['organization' => new OrganizationResource($organization)],
                Redirect::route('organizations.dashboard', ['organizationId' => $organization->id])
                    ->with('successAlert', __('organizations.create.done')),
            );
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // Reads $request->route('organizationId') rather than the magic ->organizationId property
    // -- SCRUM-116 flagged the same magic-property route-param bypass pattern in other
    // controllers; deliberately not repeating it here.
    public function update(UpdateOrganizationRequest $request)
    {
        try {
            $organization = OrganizationService::new()->updateOrganization(
                OrganizationDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                    'name' => $request->name,
                    'legalName' => $request->legalName,
                    'registrationNumber' => $request->registrationNumber,
                    'description' => $request->description,
                    'email' => $request->email,
                    'phone' => $request->phone,
                    'isProvider' => $request->has('isProvider') ? $request->boolean('isProvider') : null,
                    'isConsumer' => $request->has('isConsumer') ? $request->boolean('isConsumer') : null,
                    'selfApplyEnabled' => $request->has('selfApplyEnabled') ? $request->boolean('selfApplyEnabled') : null,
                    'logo' => $request->file('logo'),
                    'deleteLogo' => $request->boolean('deleteLogo'),
                ])
            );

            return $this->successResponse($request, ['organization' => new OrganizationResource($organization)]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function show(Request $request)
    {
        try {
            $organization = OrganizationService::new()->getOrganization(
                OrganizationDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                ])
            );

            return response()->json(['organization' => new OrganizationResource($organization)]);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    // Org admin dashboard (SCRUM-165/TT-6.5a). A non-admin (or a nonexistent organizationId)
    // never reaches a raw error page -- redirected home with the same message show()'s JSON
    // callers already get, since this is a browser navigation, not an API call.
    public function dashboard(Request $request)
    {
        try {
            $dto = OrganizationDTO::new()->fromArray([
                'user' => $request->user(),
                'organization' => Organization::find($request->route('organizationId')),
            ]);

            $organization = OrganizationService::new()->getOrganization($dto);
            $dto->organization = $organization;

            // Each paginator's path defaults to the CURRENT request's URL (this dashboard route),
            // not the dedicated JSON list endpoint -- left alone, links.next would point back at
            // this Inertia page, which the frontend's plain axios "load more" GET can't consume
            // (no X-Inertia header means it gets the full HTML page, not JSON). Explicitly
            // pointing each paginator at its own dedicated route keeps "load more" working
            // identically whether the page came via these initial props or a later fetch.
            $counsellors = null;
            if ($organization->is_provider) {
                $counsellorsPaginator = OrganizationService::new()->getOrganizationCounsellors($dto);
                $counsellorsPaginator->setPath(route('organizations.counsellors.index', ['organizationId' => $organization->id]));
                $counsellors = $this->paginatedResource(OrganizationCounsellorResource::collection($counsellorsPaginator));
            }

            $members = null;
            if ($organization->is_consumer) {
                $membersPaginator = OrganizationService::new()->getOrganizationMembers($dto);
                $membersPaginator->setPath(route('organizations.members.index', ['organizationId' => $organization->id]));
                $members = $this->paginatedResource(OrganizationMemberResource::collection($membersPaginator));
            }

            $requestQueuePaginator = OrganizationService::new()->getOrganizationRequestQueue($dto);
            $requestQueuePaginator->setPath(route('organizations.requests.index', ['organizationId' => $organization->id]));

            // Not paginated -- an org's admin list is expected to stay small, unlike the
            // counsellor/member/request lists above (SCRUM-166/TT-6.5a2).
            $admins = OrganizationAdminResource::collection($organization->admins);

            return Inertia::render('Organization/Show', [
                'organization' => new OrganizationResource($organization),
                'counsellors' => $counsellors,
                'members' => $members,
                'requestQueue' => $this->paginatedResource(RequestResource::collection($requestQueuePaginator)),
                'admins' => $admins,
                // SCRUM-553: only an owner may change the legal name and registration number (the server enforces it;
                // this shapes the edit form).
                'viewerIsOwner' => $organization->isOwnedBy($request->user()),
                // SCRUM-544 (P8-4): null unless the revenue share is on and this is a provider.
                'payoutAccount' => OrganizationPayoutAccountService::new()->getDashboardSection($dto),
                // SCRUM-545 (P8-5): the same conditions.
                'payouts' => OrganizationPayoutService::new()->getDashboardSection($dto),
            ]);
        } catch (Throwable $th) {
            $message = $this->messageFor($th, $this->statusFor($th));

            return Redirect::route('home')->withErrors(['alert' => $message]);
        }
    }

    public function requestQueue(Request $request)
    {
        try {
            $requests = OrganizationService::new()->getOrganizationRequestQueue(
                OrganizationDTO::new()->fromArray([
                    'user' => $request->user(),
                    'organization' => Organization::find($request->route('organizationId')),
                ])
            );

            return RequestResource::collection($requests);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // "My organizations" (TT-6.6b) -- self-scoped to the authenticated user, feeding TT-6.5b/c's
    // own org-selection UI.
    public function myCounsellorAffiliations(Request $request)
    {
        try {
            $affiliations = OrganizationService::new()->getMyOrganizationCounsellorAffiliations($request->user());

            return MyOrganizationCounsellorAffiliationResource::collection($affiliations);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function myMemberships(Request $request)
    {
        try {
            $memberships = OrganizationService::new()->getMyOrganizationMemberships($request->user());

            return MyOrganizationMembershipResource::collection($memberships);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function myAdministeredOrganizations(Request $request)
    {
        try {
            $organizations = OrganizationService::new()->getMyAdministeredOrganizations($request->user());

            return MyAdministeredOrganizationResource::collection($organizations);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // Counsellor "my organizations" dashboard (SCRUM-167/TT-6.5b) -- the counsellor-facing
    // counterpart to SCRUM-165's org admin dashboard() above. Same "never a raw error page on a
    // browser navigation" pattern, including for the no-counsellor-account case.
    // Reachable by any authenticated user, not just counsellors (SCRUM-168/TT-6.5c) -- the
    // counsellor-only sections (affiliations, request queue, browse-and-apply) are simply omitted
    // for a user with no Counsellor account, rather than redirecting them away from a page whose
    // very name ("My Organizations") applies to plain members too. Mirrors SCRUM-165's own
    // is_provider/is_consumer conditional-section pattern on the org-admin dashboard.
    public function myOrganizationsDashboard(Request $request)
    {
        try {
            $user = $request->user();
            $counsellor = $user->counsellor;

            $affiliations = null;
            $requestQueue = null;
            if ($counsellor) {
                $affiliationsPaginator = OrganizationService::new()->getMyOrganizationCounsellorAffiliations($user);
                $affiliationsPaginator->setPath(route('organizations.mine.counsellor_affiliations'));
                $affiliations = $this->paginatedResource(MyOrganizationCounsellorAffiliationResource::collection($affiliationsPaginator));

                $requestQueuePaginator = OrganizationService::new()->getMyOrganizationRequestQueue($user);
                $requestQueuePaginator->setPath(route('organizations.mine.requests'));
                $requestQueue = $this->paginatedResource(OrganizationRequestResource::collection($requestQueuePaginator));
            }

            $membershipsPaginator = OrganizationService::new()->getMyOrganizationMemberships($user);
            $membershipsPaginator->setPath(route('organizations.mine.memberships'));

            // SCRUM-173: any user can administer an org (independent of counsellor/member
            // status), so this -- like memberships above -- is always fetched, never gated
            // behind $counsellor.
            $administeredPaginator = OrganizationService::new()->getMyAdministeredOrganizations($user);
            $administeredPaginator->setPath(route('organizations.mine.administered'));

            $applicationsPaginator = OrganizationService::new()->getMyPendingMemberApplications($user);
            $applicationsPaginator->setPath(route('organizations.mine.applications'));

            return Inertia::render('Organization/MyOrganizations', [
                'affiliations' => $affiliations,
                'requestQueue' => $requestQueue,
                'memberships' => $this->paginatedResource(MyOrganizationMembershipResource::collection($membershipsPaginator)),
                'pendingApplications' => $this->paginatedResource(OrganizationRequestResource::collection($applicationsPaginator)),
                'administeredOrganizations' => $this->paginatedResource(MyAdministeredOrganizationResource::collection($administeredPaginator)),
            ]);
        } catch (Throwable $th) {
            $message = $this->messageFor($th, $this->statusFor($th));

            return Redirect::route('home')->withErrors(['alert' => $message]);
        }
    }

    // SCRUM-415: the member's own applications still waiting for an answer (the dashboard's next pages).
    public function myPendingMemberApplications(Request $request)
    {
        try {
            return OrganizationRequestResource::collection(
                OrganizationService::new()->getMyPendingMemberApplications($request->user())
            );
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    public function myOrganizationRequestQueue(Request $request)
    {
        try {
            $requests = OrganizationService::new()->getMyOrganizationRequestQueue($request->user());

            return OrganizationRequestResource::collection($requests);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }

    // A paginated resource collection's data/links/meta envelope is only produced by
    // Laravel's Responsable::toResponse() -- nesting the collection directly inside another
    // array (as an Inertia prop) would otherwise serialize as a flat array with the pagination
    // metadata silently dropped (same class of bug already fixed for controller JSON responses
    // in SCRUM-159).
    private function paginatedResource(AnonymousResourceCollection $resource): array
    {
        return $resource->response()->getData(true);
    }
}
