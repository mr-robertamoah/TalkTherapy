<?php

namespace App\Http\Controllers;

use App\Actions\AccountSetup\SearchPeopleForSetupAction;
use App\Http\Requests\SearchPeopleForSetupRequest;
use App\Support\AdminSearch;
use Illuminate\Http\JsonResponse;

// SCRUM-575 (SCRUM-573 M2): GET ?search=&role= for the account setup forms' people picker (AdminPersonPicker.vue).
// Fewer than AdminSearch::MIN characters searches nothing.
class AdminPeoplePickerController extends Controller
{
    public function __invoke(SearchPeopleForSetupRequest $request): JsonResponse
    {
        $term = AdminSearch::term($request);

        return response()->json([
            'data' => $term === null ? [] : SearchPeopleForSetupAction::new()->execute(
                $request->user(),
                $term,
                $request->validated('role') ?? 'any',
            ),
        ]);
    }
}
