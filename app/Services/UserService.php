<?php

namespace App\Services;

use App\Actions\EnsureIsAdminAction;
use App\Actions\EnsureIsSuperAdminAction;
use App\Actions\Guardianship\EnsureCanHaveNewGuardianAction;
use App\Actions\Suspension\EnsureCanDeleteOwnAccountWhileSuspendedAction;
use App\Actions\User\CreateGuardianshipRequestAction;
use App\Actions\User\DeleteGuardianshipAction;
use App\Actions\User\DeleteUserAction;
use App\Actions\User\EnsureCanUpdateGuardianshipAction;
use App\Actions\User\EnsureCanUpdateUserByAdminAction;
use App\Actions\User\EnsureGuardianshipExistsAction;
use App\Actions\User\EnsureRequestDataIsValidAction;
use App\Actions\User\EnsureUserCanBeGuardianAction;
use App\Actions\User\EnsureUserDoesNotHaveAGuardianshipRequestAction;
use App\Actions\User\EnsureUserExistsAction;
use App\Actions\User\EnsureUserIsNotAlreadyGuardianAction;
use App\Actions\User\SubmitAgeVerificationAction;
use App\Actions\User\UpdateUserAction;
use App\DTOs\CreateRequestDTO;
use App\DTOs\GetGuardianshipDTO;
use App\DTOs\GetUsersDTO;
use App\DTOs\SubmitAgeVerificationDTO;
use App\DTOs\UpdateUserDTO;
use App\Enums\PaginationEnum;
use App\Enums\SuspensionScopeEnum;
use App\Http\Resources\GuardianshipResource;
use App\Http\Resources\UserMiniResource;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\HelpRequest;
use App\Models\Session;
use App\Models\User;
use App\Support\AdminAuthority;
use App\Support\AdminInvolvement;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;

class UserService extends Service
{
    public function sendGuardianshipRequest(CreateRequestDTO $createRequestDTO)
    {
        EnsureRequestDataIsValidAction::new()->execute($createRequestDTO);

        EnsureCanHaveNewGuardianAction::new()->execute($createRequestDTO->from);

        EnsureUserIsNotAlreadyGuardianAction::new()->execute($createRequestDTO);

        EnsureUserDoesNotHaveAGuardianshipRequestAction::new()->execute($createRequestDTO);

        EnsureUserCanBeGuardianAction::new()->execute($createRequestDTO);

        return CreateGuardianshipRequestAction::new()->execute($createRequestDTO);
    }

    // TT-4.11b/SCRUM-303
    public function submitAgeVerification(SubmitAgeVerificationDTO $submitAgeVerificationDTO)
    {
        return SubmitAgeVerificationAction::new()->execute($submitAgeVerificationDTO);
    }

    public function deleteGuardianship(GetGuardianshipDTO $getGuardianshipDTO)
    {
        EnsureUserExistsAction::new()->execute($getGuardianshipDTO->user);

        EnsureGuardianshipExistsAction::new()->execute($getGuardianshipDTO);

        EnsureCanUpdateGuardianshipAction::new()->execute($getGuardianshipDTO);

        DeleteGuardianshipAction::new()->execute($getGuardianshipDTO);
    }

    public function updateSettings(UpdateUserDTO $updateUserDTO): User
    {
        $settings = $updateUserDTO->user->settings ? $updateUserDTO->user->settings : [];
        $updateUserDTO->user->settings = [...$settings, ...$updateUserDTO->settings];

        $updateUserDTO->user->save();

        return $updateUserDTO->user->refresh();
    }

    public function updateUserByAdmin(UpdateUserDTO $updateUserDTO): User
    {
        EnsureIsAdminAction::new()->execute($updateUserDTO);

        EnsureUserExistsAction::new()->execute($updateUserDTO->updatedUser);

        // SCRUM-587 (M3): not a ward's account, nor that of a counsellor caring for them or a ward.
        AdminAuthority::mayActOnPerson($updateUserDTO->user, $updateUserDTO->updatedUser);

        // SCRUM-425: the email, the verified tick and administrators' accounts.
        EnsureCanUpdateUserByAdminAction::new()->execute($updateUserDTO->user, $updateUserDTO->updatedUser, $updateUserDTO->email, $updateUserDTO->emailVerified);

        $user = UpdateUserAction::new()->execute($updateUserDTO);

        return $user;
    }

    public function deleteUserByAdmin(UpdateUserDTO $updateUserDTO): void
    {
        EnsureIsSuperAdminAction::new()->execute($updateUserDTO);

        EnsureUserExistsAction::new()->execute($updateUserDTO->updatedUser);

        // SCRUM-587 (M3): not a ward's account, nor that of a counsellor caring for them or a ward.
        AdminAuthority::mayActOnPerson($updateUserDTO->user, $updateUserDTO->updatedUser);

        // SCRUM-363 (security review): not a way round the block on deleting your own account while
        // suspended.
        if ($updateUserDTO->updatedUser->is($updateUserDTO->user)) {
            EnsureCanDeleteOwnAccountWhileSuspendedAction::new()->execute($updateUserDTO->user);
        }

        DeleteUserAction::new()->execute($updateUserDTO);
    }

    // SCRUM-555: Admin > People > Users -- every account but the viewer's own, newest first (by id: the order they
    // joined, and the primary key's index), 20 a page (AdminListFilters). Searched by names, username and email (all
    // shown on the page), and filtered by the role the row shows (an administrator first, then a counsellor), a
    // verified email, an account suspension in force, and being under 18 (a date of birth under 18 years ago; "18 or
    // over" needs one too). A suspension the viewer is involved in doesn't count, as on the row (AdminUserResource):
    // someone suspended only by those is "not suspended" to them (AdminInvolvement::suspensionIds()).
    public const ADMIN_LIST_OPTIONS = [
        'role' => ['admin' => 'administrator', 'counsellor' => 'counsellor', 'user' => 'user'],
        'verified' => ['yes' => 'verified', 'no' => 'not verified'],
        'suspended' => ['yes' => 'suspended', 'no' => 'not suspended'],
        'minor' => ['yes' => 'under 18', 'no' => '18 or over'],
    ];

    public function getUsersForAdmin(?User $viewer, AdminListFilters $list): LengthAwarePaginator
    {
        if (is_null($viewer) || $viewer->isNotAdmin()) {
            throw new AuthorizationException('You are not authorized to list users.');
        }

        $adultsFrom = now()->subYearsNoOverflow(18)->toDateString();
        $accountSuspension = fn ($query) => $query->active()->covering(SuspensionScopeEnum::account)
            ->whereNotIn('suspensions.id', AdminInvolvement::suspensionIds($viewer));

        $query = User::query()
            ->whereNot('id', $viewer->id)
            ->when($list->search, fn ($query, $term) => AdminSearch::person($query, $term, withEmail: true))
            ->when($list->option('role'), fn ($query, $role) => match ($role) {
                'admin' => $query->whereHas('administrator'),
                'counsellor' => $query->whereDoesntHave('administrator')->whereHas('counsellor'),
                default => $query->whereDoesntHave('administrator')->whereDoesntHave('counsellor'),
            })
            ->when($list->option('verified'), fn ($query, $verified) => $verified === 'yes'
                ? $query->whereNotNull('email_verified_at')
                : $query->whereNull('email_verified_at'))
            ->when($list->option('suspended'), fn ($query, $suspended) => $suspended === 'yes'
                ? $query->whereHas('suspensions', $accountSuspension)
                : $query->whereDoesntHave('suspensions', $accountSuspension))
            ->when($list->option('minor'), fn ($query, $minor) => $query->whereNotNull('dob')
                ->whereDate('dob', $minor === 'yes' ? '>' : '<=', $adultsFrom))
            ->orderByDesc('id');

        $users = $list->paginate($query);
        self::loadForAdminRows($users->getCollection());

        return $users;
    }

    // SCRUM-430: everything a row of the admin users list shows (AdminUserResource), loaded for a page of them at once --
    // and for the one person an admin action sends back, so the row keeps showing the same. SCRUM-193: the avatar;
    // SCRUM-424: a scheduled two-factor reset; the role and whether the account is suspended; and, for the few that are
    // (security review), the suspensions behind it with what Suspension::involves reads, so the resource can hide it
    // from an administrator involved in one -- as the suspensions list does. That check still asks a few questions of
    // its own per suspended row (a therapy's members: TherapyTrait::involvesInOversight), as on the suspensions list
    // -- a page at most; other rows add none.
    public static function loadForAdminRows(EloquentCollection $users): EloquentCollection
    {
        $suspended = fn ($q) => $q->active()->covering(SuspensionScopeEnum::account);

        $users->load(['administrator', 'avatarFile', 'pendingTwoFactorReset'])
            ->loadExists(['counsellor', 'suspensions as account_suspended' => $suspended]);

        $users->where('account_suspended', true)->values()->load(['suspensions' => fn ($q) => $suspended($q)->with([
            'report.addedby' => fn ($morph) => $morph->morphWith([Counsellor::class => ['user']]),
            'report.reportable' => fn ($morph) => $morph->morphWith([Session::class => ['for'], HelpRequest::class => ['user']]),
        ])]);

        return $users;
    }

    public static function forAdminRow(User $user): User
    {
        return self::loadForAdminRows(new EloquentCollection([$user]))->first();
    }

    public function getUsers(GetUsersDTO $getUsersDTO)
    {
        // SCRUM-363: an empty search used to list everyone.
        if (trim((string) $getUsersDTO->like) === '') {
            return [];
        }

        $query = User::query();

        if ($getUsersDTO->user) {
            $query->whereNot('id', $getUsersDTO->user->id);
        }

        // Grouped (whereContains), so the ORs can't escape the "not yourself" filter above.
        $query->whereContains(['username', 'firstName', 'lastName', 'otherNames'], trim($getUsersDTO->like));

        // SCRUM-441: the guardian picker lists only who could be a guardian (EnsureUserCanBeGuardianAction's rule):
        // 18 or over, with a verified email -- never a minor.
        // Only for someone with a date of birth that makes them under 18 (security and code reviews): run with and
        // without it by anyone else -- an adult, or a new account with no date of birth -- it would pick out who is a
        // minor. NoOverflow, so 29 February agrees with User::isAdult().
        if ($getUsersDTO->for === GetUsersDTO::FOR_GUARDIAN && (! $getUsersDTO->user?->dob || $getUsersDTO->user->isAdult())) {
            return [];
        }

        $query->when($getUsersDTO->for === GetUsersDTO::FOR_GUARDIAN, fn ($q) => $q
            ->whereNotNull('email')->whereNotNull('email_verified_at')
            ->whereNotNull('dob')->whereDate('dob', '<=', now()->subYearsNoOverflow(18)->toDateString()));

        // SCRUM-359: this feeds the guardian and organisation invite pickers.
        $query->whereDoesntHave('suspensions', fn ($q) => $q->active()->where('scope', SuspensionScopeEnum::account->value));

        return UserMiniResource::collection($query->paginate(PaginationEnum::preferencesPagination->value));
    }

    public function getGuardianship(User $user)
    {
        $query = Guardianship::query()->with(['guardian', 'ward']);

        $query->where('ward_id', $user->id);
        $query->orWhere(function ($query) use ($user) {
            $query->where('guardian_id', $user->id);
        });

        return GuardianshipResource::collection(
            $query->latest()->get()
        );
    }
}
