<?php

namespace App\Http\Controllers;

use App\Actions\Counsellor\EnsureCanDeleteCounsellorAction;
use App\Actions\EnsureNameStaysRetrievableAction;
use App\Actions\Guardianship\HandleGuardianLossAction;
use App\Actions\Guardianship\RemoveGuardianFromWardAction;
use App\Actions\Notification\PruneNotificationsAction;
use App\Actions\Organization\RecordAccountDeletionRosterChangesAction;
use App\Actions\Suspension\EnsureCanDeleteOwnAccountWhileSuspendedAction;
use App\Actions\User\EnsureDobChangeIsAllowedAction;
use App\Actions\User\GetCounsellorCreationStepOfUserAction;
use App\Actions\User\HasSubmittedAgeVerificationAction;
use App\Actions\User\RequestEmailChangeAction;
use App\Actions\User\UpdateUserAvatarAction;
use App\DTOs\CheckNameRetrievabilityDTO;
use App\DTOs\DeleteCounsellorDTO;
use App\DTOs\EnsureDobChangeIsAllowedDTO;
use App\DTOs\UpdateUserAvatarDTO;
use App\Enums\NotificationCategoryEnum;
use App\Exceptions\CannotDeleteCounsellorException;
use App\Exceptions\DobChangeRequiresApprovalException;
use App\Exceptions\SuspensionException;
use App\Http\Requests\ProfileUpdateRequest;
use App\Http\Requests\UpdateUserAvatarRequest;
use App\Models\PushSubscription;
use App\Notifications\EmailChangedNotification;
use App\Support\GoogleSignIn;
use App\Support\OrganizationsFeature;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function show(Request $request): Response
    {
        return Inertia::render('Profile/Show', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            'counsellorCreationStep' => GetCounsellorCreationStepOfUserAction::new()->execute($request->user()),
            // TT-4.10e/SCRUM-294: flashed by update() below when a dob edit was held for
            // guardian/admin approval instead of applied immediately -- only present on the one
            // page load immediately after that redirect (standard Laravel flash semantics).
            'dobChangePendingApproval' => (bool) session('dobChangePendingApproval'),
            // TT-4.11b/SCRUM-303 bug (found during TT-4.11e/SCRUM-306's closeout QA pass):
            // AgeVerificationSection.vue previously tracked whether a request was pending using
            // only its own local, in-session `submitted` ref -- initialized to `false` on every
            // fresh page load regardless of actual server-side state, so a user with a genuinely
            // still-pending request saw "submit a statement" (implying none exists) instead of
            // "submit another statement" until they submitted again in that same session. Unlike
            // `dobChangePendingApproval` above (a one-time flash, correct for a notice that only
            // matters right after its own redirect), this needs to reflect DURABLE state on every
            // load, so it's a real query, not a flash.
            //
            // Deliberately "has ever submitted," not "has a pending one" (qa-engineer finding,
            // second pass): "submit another statement" is accurate whether the prior submission
            // is still pending, accepted, or rejected -- a decided request doesn't retroactively
            // make it as if none was ever sent. Scoping this to pending-only left the label
            // silently reverting to "submit a statement" the moment a request was decided, the
            // same class of bug this ticket set out to fix, just shifted to a different state
            // transition. See HasSubmittedAgeVerificationAction's own doc comment for why this is
            // a distinct question from GetPendingAgeVerificationRequestAction (still used,
            // correctly, by SubmitAgeVerificationAction's own idempotent-reuse logic).
            'hasSubmittedAgeVerification' => HasSubmittedAgeVerificationAction::new()->execute($request->user()),
            // SCRUM-39 (TT-5.4d): how long their notifications are kept.
            'notificationRetention' => [
                'days' => $request->user()->notification_retention_days,
                'defaultDays' => PruneNotificationsAction::defaultDays(),
                'options' => array_values(array_map('intval', config('notifications.retention_options'))),
            ],
            // SCRUM-40 (TT-5.5): email and in-app, per kind of notification -- on unless they switched it off. SCRUM-600: no
            // organisation kind while organisations are switched off.
            'notificationChannels' => array_map(fn (NotificationCategoryEnum $category) => [
                'key' => $category->value,
                'label' => $category->label(),
                'description' => $category->description(),
                'mail' => $request->user()->wantsNotification($category, 'mail'),
                'database' => $request->user()->wantsNotification($category, 'database'),
            ], array_values(array_filter(NotificationCategoryEnum::cases(), fn (NotificationCategoryEnum $category) => (! $category->forCounsellorsOnly() || $request->user()->counsellor()->exists())
                && ($category !== NotificationCategoryEnum::organisations || OrganizationsFeature::enabled())))),
            // SCRUM-455: the Google sign-in card -- while Google sign-in is on, or the account is connected (so it can
            // always be disconnected); when connected, since when (never the Google account's id or email).
            'googleSignIn' => filled($request->user()->google_id) || GoogleSignIn::available() ? [
                'connectedAt' => $request->user()->google_id ? $request->user()->google_linked_at?->toIso8601String() : null,
                'connected' => filled($request->user()->google_id),
                'canConnect' => GoogleSignIn::connectable(),
            ] : null,
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        EnsureNameStaysRetrievableAction::new()->execute(
            CheckNameRetrievabilityDTO::new()->fromArray([
                'newName' => constructName(
                    $request->firstName,
                    $request->lastName,
                    $request->otherNames,
                ),
                'user' => $request->user(),
                'changing' => 'user',
            ])
        );

        $newDob = $request->dob ?: null;
        $dobChangeRequiresApproval = false;

        // TT-4.10c/SCRUM-292: dob is deliberately excluded from the direct fill()/save() below
        // when this throws -- everything else the user submitted in the same form still saves
        // immediately (a pending guardian/admin approval for the dob specifically shouldn't hold
        // an unrelated name/email/gender/country edit hostage). EnsureDobChangeIsAllowedAction has
        // already created the pending approval Request by the time this throws.
        try {
            EnsureDobChangeIsAllowedAction::new()->execute(
                EnsureDobChangeIsAllowedDTO::new()->fromArray([
                    'user' => $request->user(),
                    'actor' => $request->user(),
                    'newDob' => $newDob,
                ])
            );
        } catch (DobChangeRequiresApprovalException) {
            $dobChangeRequiresApproval = true;
        }

        $fillData = $request->safe()->except('current_password');
        $fillData['dob'] = $dobChangeRequiresApproval ? $request->user()->dob : $newDob;

        // SCRUM-427: a new address waits for its owner to confirm it (RequestEmailChangeAction, below); only removing the
        // email applies at once.
        $newEmail = $request->changesEmail() && filled($request->validated('email')) ? $request->validated('email') : null;
        if ($newEmail || ! $request->changesEmail()) {
            unset($fillData['email']);
        }

        // SCRUM-422: who to tell if the email changes -- the address before, if it was verified -- and by the name they knew
        // (code review: not one set in this same request).
        $previousEmail = $request->user()->email_verified_at ? $request->user()->email : null;
        $previousName = $request->user()->name ?: $request->user()->username;

        $request->user()->fill($fillData);

        $emailChanged = $request->user()->isDirty('email');

        if ($emailChanged) {
            $request->user()->email_verified_at = null;
        }

        // TT-4.11c/SCRUM-304 security-review finding: an admin-verified dob (SubmitAgeVerification
        // /RespondToAgeVerificationRequestAction) must not silently keep reading as "verified"
        // once dob itself changes through this direct, unrelated path -- mirrors the email_verified_at
        // clearing just above exactly. $dobChangeRequiresApproval requests never reach here with an
        // actually-changed dob (the gate above holds `dob` at its current value in that case), so
        // this only ever fires for a genuine, immediately-applied dob edit.
        if ($request->user()->isDirty('dob')) {
            $request->user()->dob_verified_at = null;
        }

        // SCRUM-382: a dob edit (clearing it included) that leaves them paused for a missing guardian
        // runs the loss handling, as a guardian going would. Any other edit just saves (no row lock).
        if ($request->user()->isDirty('dob')) {
            HandleGuardianLossAction::new()->saveDobEdit($request->user());
        } else {
            $request->user()->save();
        }

        // SCRUM-422 (security review): a new email -- often because they suspect someone else is in -- ends the account's
        // other sessions (the password was just confirmed). Rehashes the same password, which changes the sessions'
        // fingerprint (EndStaleSessions).
        if ($emailChanged || $newEmail) {
            Auth::logoutOtherDevices($request->validated('current_password'));
            // "Remember me" elsewhere too (SCRUM-427 security review) -- this browser keeps its session, and signs in
            // again next time if its cookie goes.
            $request->user()->forceFill(['remember_token' => Str::random(60)])->save();
        }

        if ($newEmail) {
            RequestEmailChangeAction::new()->execute($request->user(), $newEmail, name: $previousName);
        } elseif ($emailChanged) {
            // Removing the email also drops a new address that was waiting (code review: decided -- no surprise address
            // turning up later).
            RequestEmailChangeAction::new()->cancel($request->user());
            EmailChangedNotification::sendTo($previousEmail, $previousName, $request->user()->email);
        }

        return Redirect::route('profile.show')->with(
            $dobChangeRequiresApproval ? ['dobChangePendingApproval' => true] : []
        );
    }

    /**
     * Update (or delete) the authenticated user's own avatar.
     */
    public function updateAvatar(UpdateUserAvatarRequest $request): RedirectResponse
    {
        UpdateUserAvatarAction::new()->execute(
            UpdateUserAvatarDTO::new()->fromArray([
                'user' => $request->user(),
                'avatar' => $request->file('avatar'),
                'deleteAvatar' => $request->boolean('deleteAvatar'),
            ])
        );

        return Redirect::route('profile.show');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        // SCRUM-363
        try {
            EnsureCanDeleteOwnAccountWhileSuspendedAction::new()->execute($user);
        } catch (SuspensionException $e) {
            throw ValidationException::withMessages(['password' => $e->getMessage()]);
        }

        // A counsellor with pending sessions can't just stop being a counsellor (see
        // CounsellorController::deleteCounsellor / EnsureCanDeleteCounsellorAction) -- deleting
        // the whole account shouldn't be a way around that same safeguard, so it's enforced
        // here too before anything is deleted.
        if ($user->counsellor) {
            try {
                EnsureCanDeleteCounsellorAction::new()->execute(
                    DeleteCounsellorDTO::new()->fromArray([
                        'user' => $user,
                        'counsellor' => $user->counsellor,
                    ])
                );
            } catch (CannotDeleteCounsellorException) {
                throw ValidationException::withMessages([
                    'password' => 'You have pending counsellor sessions. Please complete or cancel them before deleting your account.',
                ]);
            }
        }

        DB::transaction(function () use ($user) {
            // Soft-delete the linked Counsellor record too -- otherwise it's left active with a
            // deleted user behind it, and anything that renders that counsellor (random
            // counsellor listings, a therapy's assigned counsellor, etc.) crashes trying to read
            // properties off the now-missing user relationship.
            $user->counsellor?->delete();

            // SCRUM-288: before the account goes -- each ward this leaves with no active guardian
            // is paused, and this guardian's video consents for them lapse.
            RemoveGuardianFromWardAction::new()->forAllWardsOf($user, RemoveGuardianFromWardAction::GUARDIAN_DELETED);

            // SCRUM-399: none of their devices is alerted again (anonymisation would remove them much later).
            PushSubscription::query()->where('user_id', $user->id)->delete();

            // SCRUM-553: leaving every organisation they helped run is recorded as a removal (and its effects).
            $organizationRoles = RecordAccountDeletionRosterChangesAction::rolesOf($user);

            $user->delete();

            RecordAccountDeletionRosterChangesAction::new()->execute($user, $organizationRoles);
        });

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // SCRUM-406: as on sign-out -- the closed account's pages don't stay readable in the browser's history.
        Inertia::clearHistory();

        return Redirect::to('/');
    }
}
