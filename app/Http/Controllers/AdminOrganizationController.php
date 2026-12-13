<?php

namespace App\Http\Controllers;

use App\Actions\Admin\GetOrganizationForAdminAction;
use App\Actions\Admin\GetOrganizationsForAdminAction;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Resources\AdminOrganizationListResource;
use App\Http\Resources\AdminOrganizationResource;
use App\Models\Organization;
use App\Support\AdminSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;

// SCRUM-526: Admin > People > Organisations and an organisation's own admin page. Read-only: the verification is
// answered through requests.respond (EnsureUserCanRespondToRequestAction, a reason required to reject), billing on
// the organisation billing page. The `admin` middleware refuses a non-admin first; each page checks again here, and
// the actions once more.
class AdminOrganizationController extends Controller
{
    public function index(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $search = AdminSearch::term($request);
        $status = in_array($request->query('status'), GetOrganizationsForAdminAction::STATUSES, true)
            ? $request->query('status')
            : GetOrganizationsForAdminAction::ALL;

        return Inertia::render('Admin/People/Organizations', [
            'organizations' => AdminOrganizationListResource::collection(
                GetOrganizationsForAdminAction::new()->execute($request->user(), $search, $status)
            )->response()->getData(true),
            'search' => $search ?? '',
            'status' => $status,
            'statuses' => GetOrganizationsForAdminAction::STATUSES,
        ]);
    }

    public function show(Request $request)
    {
        if ($redirect = $this->refuseNonAdmin($request)) {
            return $redirect;
        }

        $organization = Organization::findOrFail($request->route('organization'));

        return Inertia::render('Admin/People/OrganizationShow', [
            'organization' => new AdminOrganizationResource(
                GetOrganizationForAdminAction::new()->execute($request->user(), $organization)
            ),
        ]);
    }

    private function refuseNonAdmin(Request $request): ?RedirectResponse
    {
        $user = $request->user();

        if (is_null($user) || $user->isNotAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        return null;
    }
}
