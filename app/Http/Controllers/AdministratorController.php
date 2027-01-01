<?php

namespace App\Http\Controllers;

use App\Actions\AccountSetup\SendAccountInviteAction;
use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\Admin\GetCounsellorsForAdminAction;
use App\Actions\Admin\GetGuardianshipsForAdminAction;
use App\Actions\Admin\GetHowTosForAdminAction;
use App\Actions\Admin\GetPlatformStatsAction;
use App\Actions\Admin\GetTestimonialsForAdminAction;
use App\Actions\Admin\GetTherapiesForAdminAction;
use App\Actions\Admin\GetVerificationRenewalsForAdminAction;
use App\Actions\Admin\GetVerificationRequestsForAdminAction;
use App\DTOs\DeleteCounsellorDTO;
use App\DTOs\GetCounsellorStatsForAdminDTO;
use App\DTOs\GetModelsForAdminDTO;
use App\DTOs\UpdateUserDTO;
use App\Enums\RequestStatusEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Requests\AdminUpdateUserRequest;
use App\Http\Resources\AdminCounsellorResource;
use App\Http\Resources\AdminCounsellorVerificationRenewalResource;
use App\Http\Resources\AdminCounsellorVerificationRequestResource;
use App\Http\Resources\AdminGuardianshipResource;
use App\Http\Resources\AdministratorResource;
use App\Http\Resources\AdminUserResource;
use App\Http\Resources\HowToResource;
use App\Http\Resources\TestimonialResource;
use App\Models\Counsellor;
use App\Models\Profession;
use App\Models\User;
use App\Services\CounsellorService;
use App\Services\UserService;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use App\Support\CounsellorVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

class AdministratorController extends Controller
{
    // SCRUM-387 (+ SCRUM-49): the admin area's overview -- what is waiting on the administrators
    // and the platform figures. The `admin` route middleware refuses a non-admin first; each page
    // checks again here.
    public function show(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $user = $request->user();

        return Inertia::render('Admin/Overview', [
            'administrator' => new AdministratorResource($user->administrator),
            'toDo' => GetAdminToDoCountsAction::new()->execute($user),
            'stats' => GetPlatformStatsAction::new()->execute($user),
        ]);
    }

    // SCRUM-387: the old /administrator tabs, each a page now. SCRUM-555: each list is paged and filtered on the page
    // itself (AdminListFilters: 20 a page, the page and filters in the URL), no longer over a JSON API.
    public function users(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $list = AdminListFilters::fromRequest($request, options: UserService::ADMIN_LIST_OPTIONS, search: true);

        return Inertia::render('Admin/People/Users', [
            'users' => fn () => $list->toProp(AdminUserResource::collection(UserService::new()->getUsersForAdmin($request->user(), $list))),
            // SCRUM-574: what the "Create user" form says about the invite's lifetime (0: under a day).
            'inviteExpiryDays' => SendAccountInviteAction::expiryDays(),
        ]);
    }

    // SCRUM-491: every therapy, to delete one from the admin area (GetTherapiesForAdminAction). ?type=group for groups.
    // SCRUM-555: 20 a page, filtered by status; `type` is the page's own (it isn't one of the list's filters).
    public function therapies(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $type = $request->query('type') === GetTherapiesForAdminAction::GROUP ? GetTherapiesForAdminAction::GROUP : GetTherapiesForAdminAction::INDIVIDUAL;
        $list = AdminListFilters::fromRequest($request, statuses: GetTherapiesForAdminAction::statuses(), search: true);

        return Inertia::render('Admin/Therapies', [
            'therapies' => fn () => $list->toProp(GetTherapiesForAdminAction::new()->execute($request->user(), $type, $list)),
            'type' => $type,
        ]);
    }

    public function counsellors(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $list = AdminListFilters::fromRequest($request, options: GetCounsellorsForAdminAction::options(), search: true);

        return Inertia::render('Admin/People/Counsellors', [
            'counsellors' => fn () => $list->toProp(AdminCounsellorResource::collection(GetCounsellorsForAdminAction::new()->execute($request->user(), $list))),
            // SCRUM-576: the "Add counsellor" form's profession choices -- super administrators only (the form is theirs).
            'professions' => fn () => $request->user()->isSuperAdmin()
                ? Profession::query()->orderBy('name')->get(['id', 'name'])->map(fn (Profession $p) => ['id' => $p->id, 'name' => $p->name])->all()
                : [],
            'inviteExpiryDays' => fn () => SendAccountInviteAction::expiryDays(),
            // How long the reason for "Add counsellor" and "Verify now" may be (the server's one definition).
            'reasonLimits' => ['min' => CounsellorVerification::REASON_MIN, 'max' => CounsellorVerification::REASON_MAX],
        ]);
    }

    // SCRUM-577 (SCRUM-573 M4): every guardianship (GetGuardianshipsForAdminAction), 20 a page, searched by either
    // person and filtered by the day it was made. A super administrator links a guardian here ("Link guardian").
    public function guardianships(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $list = AdminListFilters::fromRequest($request, search: true);

        return Inertia::render('Admin/People/Guardianships', [
            'guardianships' => fn () => $list->toProp(AdminGuardianshipResource::collection(GetGuardianshipsForAdminAction::new()->execute($request->user(), $list))),
            'inviteExpiryDays' => SendAccountInviteAction::expiryDays(),
        ]);
    }

    // SCRUM-387: counsellors' verification requests (`view` requests, the default) or, SCRUM-31, their renewals
    // (`view` renewals). SCRUM-555: each a list of 20 on the page -- the requests (no prefix: page, status -- pending
    // unless another or "all" is asked for -- and from/to, the day sent) and the renewals (renewals_page,
    // renewals_state: due, the default, or ended). The page's search applies to whichever is shown; only that one is
    // computed.
    public function counsellorVerification(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $view = $request->query('view') === 'renewals' ? 'renewals' : 'requests';
        $search = AdminSearch::term($request);
        $requests = AdminListFilters::fromRequest($request, statuses: RequestStatusEnum::adminFilterChoices(), defaults: ['status' => RequestStatusEnum::pending->value]);
        $renewals = AdminListFilters::fromRequest($request, 'renewals', options: ['state' => GetVerificationRenewalsForAdminAction::STATES], defaults: ['state' => GetVerificationRenewalsForAdminAction::DUE]);

        return Inertia::render('Admin/People/CounsellorVerification', [
            'view' => $view,
            'requests' => fn () => $view === 'requests' ? $requests->toProp(AdminCounsellorVerificationRequestResource::collection(
                GetVerificationRequestsForAdminAction::new()->execute($request->user(), $requests, $search)
            )) : null,
            'renewals' => fn () => $view === 'renewals' ? $renewals->toProp(AdminCounsellorVerificationRenewalResource::collection(
                GetVerificationRenewalsForAdminAction::new()->execute($request->user(), $renewals, $search)
            )) : null,
            'renewalWindowDays' => CounsellorVerification::renewalWindowDays(),
            // SCRUM-390
            'search' => $search ?? '',
        ]);
    }

    // SCRUM-555: paged, searched and filtered here (GetTestimonialsForAdminAction), no longer over the public list.
    public function testimonials(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $list = AdminListFilters::fromRequest($request, statuses: GetTestimonialsForAdminAction::STATUSES, search: true);

        return Inertia::render('Admin/Content/Testimonials', [
            'testimonials' => fn () => $list->toProp(TestimonialResource::collection(GetTestimonialsForAdminAction::new()->execute($request->user(), $list))),
        ]);
    }

    // SCRUM-527: server-paged and searched, like the other admin lists (GetHowTosForAdminAction). SCRUM-555: 20 a page,
    // the shared filter bar.
    public function howTos(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $list = AdminListFilters::fromRequest($request, search: true);

        return Inertia::render('Admin/Content/HowTos', [
            'howTos' => fn () => $list->toProp(HowToResource::collection(GetHowTosForAdminAction::new()->execute($request->user(), $list))),
        ]);
    }

    // SCRUM-387: the sidebar's badges, as JSON (admin.badges) -- only the counts, never a page's own
    // queries. The `admin` middleware refuses a non-admin; badges() is empty for one anyway.
    public function badges(Request $request): JsonResponse
    {
        return response()->json(['badges' => GetAdminToDoCountsAction::new()->badges($request->user())]);
    }

    private function refuseNonAdmin(Request $request): ?RedirectResponse
    {
        $user = $request->user();

        if (is_null($user) || $user->isNotAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        return null;
    }

    // The "Trigger a payout" typeahead on the payouts page (admin.counsellors). The counsellors list itself is paged on
    // its page (counsellors(), SCRUM-555).
    public function getCounsellors(Request $request)
    {
        $search = AdminSearch::term($request);

        return CounsellorService::new()->geCounsellorsForAdmin(
            GetModelsForAdminDTO::new()->fromArray([
                'user' => $request->user(),
                'filterType' => $request->filterType,
                'filterValue' => $request->filterValue,
                'search' => $search,
            ])
        );
    }

    // Every lookup below reads $request->route('userId'/'counsellorId') rather than the magic
    // ->userId/->counsellorId properties -- see the identical fix/rationale in SessionController
    // (SCRUM-116/SCRUM-130).
    public function updateUser(AdminUpdateUserRequest $request)
    {
        try {
            $updatedUser = User::find($request->route('userId'));

            $user = UserService::new()->updateUserByAdmin(
                UpdateUserDTO::new()->fromArray([
                    'user' => $request->user(),
                    'updatedUser' => $updatedUser,
                    'firstName' => $request->firstName,
                    'lastName' => $request->lastName,
                    'otherNames' => $request->otherNames,
                    // SCRUM-425: a field left out keeps its value (leaving out emailVerified used to un-verify the email).
                    'email' => $request->has('email') ? $request->email : $updatedUser?->email,
                    'country' => $request->country,
                    'emailVerified' => $request->has('emailVerified') ? $request->boolean('emailVerified') : (bool) $updatedUser?->email_verified_at,
                    'dob' => $request->dob,
                ])
            );

            // SCRUM-430: the row comes back as the list shows it (a scheduled reset, the role, suspended).
            return $this->successResponse($request, ['user' => new AdminUserResource(UserService::forAdminRow($user->fresh()))]);
        } catch (Throwable $th) {

            return $this->failureResponse($request, $th);
        }
    }

    public function deleteUser(AdminUpdateUserRequest $request)
    {
        $user = User::find($request->route('userId'));
        try {
            UserService::new()->deleteUserByAdmin(
                UpdateUserDTO::new()->fromArray([
                    'user' => $request->user(),
                    'updatedUser' => $user,
                ])
            );

            return $this->successResponse($request, ['user' => new AdminUserResource($user)]);
        } catch (Throwable $th) {

            return $this->failureResponse($request, $th);
        }
    }

    // SCRUM-134: reuses the same CounsellorService::deleteCounsellor() chain as self-service
    // deletion -- EnsureCanDeleteCounsellorAction already requires isSuperAdmin() for this branch
    // and applies the same eligibility checks (no pending sessions/in-session therapy/active
    // affiliations) as it does to a counsellor deleting their own account; there is no
    // admin-only bypass of those safety checks.
    public function deleteCounsellor(Request $request)
    {
        $counsellor = Counsellor::find($request->route('counsellorId'));

        try {
            CounsellorService::new()->deleteCounsellor(
                DeleteCounsellorDTO::new()->fromArray([
                    'user' => $request->user(),
                    'counsellor' => $counsellor,
                ])
            );

            return $this->successResponse($request, ['counsellor' => new AdminCounsellorResource($counsellor)]);
        } catch (Throwable $th) {

            return $this->failureResponse($request, $th);
        }
    }

    public function getCounsellorStats(Request $request)
    {
        return CounsellorService::new()->getCounsellorStats(
            GetCounsellorStatsForAdminDTO::new()->fromArray([
                'user' => $request->user(),
                'counsellor' => Counsellor::find($request->route('counsellorId')),
            ])
        );
    }
}
