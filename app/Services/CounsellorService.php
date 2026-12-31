<?php

namespace App\Services;

use App\Actions\Counsellor\CheckVerificationRequestRequirmentAction;
use App\Actions\Counsellor\CreateCounsellorAction;
use App\Actions\Counsellor\CreateCounsellorVerificationRequestAction;
use App\Actions\Counsellor\DeleteCounsellorAction;
use App\Actions\Counsellor\EnsureCanCreateCounsellorAction;
use App\Actions\Counsellor\EnsureCanDeleteCounsellorAction;
use App\Actions\Counsellor\EnsureCanUpdateCounsellorAction;
use App\Actions\Counsellor\EnsureCounsellorDoesNotHavePendingVerificationRequestAction;
use App\Actions\Counsellor\EnsureCounsellorExistsAction;
use App\Actions\Counsellor\EnsureDataAdequacyAction;
use App\Actions\Counsellor\EnsureUrlSignatureIsValidAction;
use App\Actions\Counsellor\EnsureUserCanBecomeCounsellorAction;
use App\Actions\Counsellor\EnsureVerificationRequestDataIsValidAction;
use App\Actions\Counsellor\GetOwnCounsellorForSettingsAction;
use App\Actions\Counsellor\UpdateCounsellorAction;
use App\Actions\Counsellor\VerifyEmailAction;
use App\Actions\CounsellorVerification\EnsureCounsellorCanRequestVerificationAction;
use App\Actions\EnsureNameStaysRetrievableAction;
use App\Actions\Payout\GetCounsellorPayoutOverviewAction;
use App\Actions\Recognition\GetVisibleRecognitionsAction;
use App\Actions\Suspension\EnsureCanDeleteOwnAccountWhileSuspendedAction;
use App\Actions\User\GetCounsellorCreationStepOfUserAction;
use App\DTOs\CheckNameRetrievabilityDTO;
use App\DTOs\CreateCounsellorDTO;
use App\DTOs\CreateLicenseDTO;
use App\DTOs\DeleteCounsellorDTO;
use App\DTOs\GetCounsellorStatsForAdminDTO;
use App\DTOs\GetModelsForAdminDTO;
use App\DTOs\UpdateCounsellorDTO;
use App\DTOs\VerifyCounsellorDTO;
use App\Enums\ConstantsEnum;
use App\Enums\PaginationEnum;
use App\Enums\RequestTypeEnum;
use App\Http\Resources\AdminCounsellorResource;
use App\Http\Resources\AdminCounsellorStatsResource;
use App\Http\Resources\OwnCounsellorRecognitionResource;
use App\Models\Counsellor;
use App\Models\LicensingAuthority;
use App\Models\User;
use App\Notifications\VerifyCounsellorEmailNotification;
use App\Support\AdminAuthority;
use App\Support\PreferenceMatch;
use App\Support\PreferenceRanking;
use Illuminate\Database\Eloquent\Builder;

class CounsellorService extends Service
{
    public function verifyEmail(UpdateCounsellorDTO $updateCounsellorDTO)
    {
        EnsureCounsellorExistsAction::new()->execute($updateCounsellorDTO);

        EnsureUrlSignatureIsValidAction::new()->execute($updateCounsellorDTO);

        VerifyEmailAction::new()->execute($updateCounsellorDTO);
    }

    public function sendVerificationEmail(UpdateCounsellorDTO $updateCounsellorDTO)
    {
        EnsureCounsellorExistsAction::new()->execute($updateCounsellorDTO);

        EnsureCanUpdateCounsellorAction::new()->execute($updateCounsellorDTO);

        $updateCounsellorDTO->counsellor->notify(new VerifyCounsellorEmailNotification);
    }

    // SCRUM-392: $requestableOnly -- the "find a counsellor" picker lists only counsellors who are
    // currently verified (they'd be refused when the request is sent anyway); the public directory
    // still lists everyone not suspended, with their verification shown.
    public function getCounsellors(?User $user, ?string $name, bool $requestableOnly = false)
    {
        $query = Counsellor::query();
        $query->when($requestableOnly, fn ($query) => $query->whereCurrentlyVerified());

        // whereName() groups its own ORs, so they can't escape the filters below.
        $query->when($name, fn ($query) => $query->whereName($name));

        // A signed-out visitor can search too (this used to fail with a null user).
        $query->when($user, fn ($q) => $q->whereNotUser($user));
        // SCRUM-359: a suspended counsellor isn't offered to anyone.
        $query->whereNotSuspended();
        // SCRUM-478: never by stars (that leaked relative star counts, ascending at that).
        $this->orderForDirectory($query, $user);
        // CounsellorMiniResource reads ->avatar; see GetOrganizationCounsellorsAction's comment
        // for why this MorphToMany needs an explicit eager load, unlike the old FK belongsTo.
        $query->with('avatarFile');

        return $query->paginate(PaginationEnum::pagination->value);
    }

    // SCRUM-478 (the user's decision, 2026-11-26): the counsellors this viewer sees in Home's "Counsellors of the month"
    // showcase first, in the showcase's own order -- GetVisibleRecognitionsAction decides who, nothing here does -- then
    // everyone else A-Z by the name Counsellor::getName() shows (their counsellor name, else the account's first and last
    // name), case-insensitively, then by id so pages never shuffle. Portable SQL: no MySQL-only FIELD().
    //
    // Name keys: the displayed name's start (counsellor name, else first name, else last name, else other names -- as
    // constructName() builds it), then last name, then other names. An anonymised account shows "Deleted user"
    // unless the counsellor name is set: those go after everyone, and its erased columns are never read.
    private function orderForDirectory(Builder $query, ?User $viewer): void
    {
        $recognisedIds = GetVisibleRecognitionsAction::new()->showcaseCounsellorIds($viewer);

        if ($recognisedIds) {
            $bindings = [];
            foreach ($recognisedIds as $position => $id) {
                array_push($bindings, $id, $position);
            }
            $bindings[] = count($recognisedIds);

            $cases = implode(' ', array_fill(0, count($recognisedIds), 'WHEN ? THEN ?'));
            $query->orderByRaw("CASE counsellors.id {$cases} ELSE ? END", $bindings);
        }

        // NULL for an anonymised account, so its erased columns never take part.
        $user = fn (string $column) => "(SELECT users.{$column} FROM users WHERE users.id = counsellors.user_id AND users.anonymised_at IS NULL)";
        $anonymised = '(SELECT users.anonymised_at FROM users WHERE users.id = counsellors.user_id)';

        $query->orderByRaw("CASE WHEN NULLIF(counsellors.name, '') IS NULL AND {$anonymised} IS NOT NULL THEN 1 ELSE 0 END")
            ->orderByRaw("LOWER(COALESCE(NULLIF(counsellors.name, ''), NULLIF({$user('firstName')}, ''), NULLIF({$user('lastName')}, ''), {$user('otherNames')}))")
            ->orderByRaw("LOWER({$user('lastName')})")
            ->orderByRaw("LOWER({$user('otherNames')})")
            ->orderBy('counsellors.id');
    }

    // The owner's extras on their public profile page (CounsellorController::show() gates it to the owner).
    public function getCounsellorData(Counsellor $counsellor): array
    {
        return [
            // TT-7.11f/SCRUM-476: every approved recognition of theirs, whatever its consent and whether or not it is
            // shown right now, for the consent controls. Nothing says why one isn't shown.
            'recognitions' => OwnCounsellorRecognitionResource::collection($counsellor->recognitions()
                ->approved()
                ->with(['consentRequests' => fn ($query) => $query->wherePending()->where('type', RequestTypeEnum::counsellorRecognition->value)->latest('id')])
                ->orderByDesc('month')
                ->get())->resolve(),
        ];
    }

    // SCRUM-522 (UI-13): the counsellor settings page -- its owner only (GetOwnCounsellorForSettingsAction).
    public function getCounsellorSettingsData(?User $user, string|int|null $counsellorId): array
    {
        $counsellor = GetOwnCounsellorForSettingsAction::new()->execute($user, $counsellorId);

        return [
            'counsellor' => $counsellor,
            'counsellorCreationStep' => GetCounsellorCreationStepOfUserAction::new()->execute($counsellor->user),
            // TT-7.6d/SCRUM-228: private financial data -- only ever on the owner's own settings page.
            'payoutOverview' => GetCounsellorPayoutOverviewAction::new()->execute($counsellor, withPendingBalances: true),
        ];
    }

    public function createCounsellor(CreateCounsellorDTO $createCounsellorDTO): Counsellor
    {
        $createCounsellorDTO = EnsureDataAdequacyAction::new()->execute($createCounsellorDTO);

        EnsureCanCreateCounsellorAction::new()->execute($createCounsellorDTO);

        EnsureUserCanBecomeCounsellorAction::new()->execute($createCounsellorDTO);

        return CreateCounsellorAction::new()->execute($createCounsellorDTO);
    }

    public function updateCounsellor(UpdateCounsellorDTO $updateCounsellorDTO): Counsellor
    {
        EnsureCounsellorExistsAction::new()->execute($updateCounsellorDTO);

        EnsureCanUpdateCounsellorAction::new()->execute($updateCounsellorDTO);

        EnsureNameStaysRetrievableAction::new()->execute(
            CheckNameRetrievabilityDTO::new()->fromArray([
                'newName' => $updateCounsellorDTO->name,
                'changing' => 'counsellor',
                'user' => $updateCounsellorDTO->user,
            ])
        );

        return UpdateCounsellorAction::new()->execute($updateCounsellorDTO);
    }

    public function deleteCounsellor(DeleteCounsellorDTO $deleteCounsellorDTO)
    {
        EnsureCounsellorExistsAction::new()->execute($deleteCounsellorDTO);

        EnsureCanDeleteCounsellorAction::new()->execute($deleteCounsellorDTO);

        // SCRUM-363: not their own profile while suspended (an admin deleting it is unaffected).
        if ($deleteCounsellorDTO->counsellor->user?->is($deleteCounsellorDTO->user)) {
            EnsureCanDeleteOwnAccountWhileSuspendedAction::new()->execute($deleteCounsellorDTO->user);
        }

        return DeleteCounsellorAction::new()->execute($deleteCounsellorDTO);
    }

    public function verifyCounsellor(VerifyCounsellorDTO $verifyCounsellorDTO)
    {
        EnsureCounsellorExistsAction::new()->execute($verifyCounsellorDTO);

        EnsureCounsellorDoesNotHavePendingVerificationRequestAction::new()->execute($verifyCounsellorDTO);

        EnsureCanUpdateCounsellorAction::new()->execute($verifyCounsellorDTO);

        // SCRUM-31: when they may ask (not a year early) -- after the check that it's theirs to ask.
        EnsureCounsellorCanRequestVerificationAction::new()->execute($verifyCounsellorDTO);

        CheckVerificationRequestRequirmentAction::new()->execute($verifyCounsellorDTO);

        EnsureVerificationRequestDataIsValidAction::new()->execute($verifyCounsellorDTO);

        $licenseSerivce = LicenseService::new();
        // Added by the counsellor themselves, or (SCRUM-587: EnsureCanUpdateCounsellorAction let only an administrator not
        // kept off them through otherwise) by that administrator on their behalf.
        $addedby = $verifyCounsellorDTO->user->is($verifyCounsellorDTO->counsellor->user)
            ? $verifyCounsellorDTO->counsellor
            : $verifyCounsellorDTO->user;

        $nationalIdLicense = $licenseSerivce->createLicense(
            CreateLicenseDTO::new()->fromArray([
                'addedby' => $addedby,
                'for' => $verifyCounsellorDTO->counsellor,
                'file' => $verifyCounsellorDTO->nationalIdFile,
                'number' => $verifyCounsellorDTO->nationalIdNumber,
                'licensingAuthority' => LicensingAuthority::query()
                    ->where('name', ConstantsEnum::nationalId->value)->first(),
            ])
        );

        $otherLicense = $licenseSerivce->createLicense(
            CreateLicenseDTO::new()->fromArray([
                'addedby' => $addedby,
                'for' => $verifyCounsellorDTO->counsellor,
                'file' => $verifyCounsellorDTO->licenseFile,
                'number' => $verifyCounsellorDTO->licenseNumber,
                'licensingAuthority' => LicensingAuthority::find($verifyCounsellorDTO->licensingAuthorityId),
            ])
        );

        $verifyCounsellorDTO = $verifyCounsellorDTO->withOtherLicense($otherLicense);
        $verifyCounsellorDTO = $verifyCounsellorDTO->withNationalIdLicense($nationalIdLicense);

        return CreateCounsellorVerificationRequestAction::new()->execute($verifyCounsellorDTO);
    }

    public function geCounsellorsForAdmin(GetModelsForAdminDTO $getModelsForAdminDTO)
    {
        if (is_null($getModelsForAdminDTO->user) || $getModelsForAdminDTO->user?->isNotAdmin()) {
            return [];
        }

        $query = Counsellor::query();

        if ($getModelsForAdminDTO->filterType == 'name') {
            $query->whereName((string) $getModelsForAdminDTO->filterValue);
        }

        // SCRUM-390: the counsellor's name, or their account's names and username.
        $query->when($getModelsForAdminDTO->search, fn ($query, $term) => $query->whereName($term));

        return AdminCounsellorResource::collection($query->with(['user', 'avatarFile', 'profession'])->paginate(
            PaginationEnum::preferencesPagination->value
        )->withQueryString());
    }

    public function getCounsellorStats(GetCounsellorStatsForAdminDTO $getCounsellorStatsForAdminDTO)
    {
        // SCRUM-587: their own profile's; otherwise not a counsellor caring for the administrator or a ward (that refusal
        // is its own message).
        $dto = $getCounsellorStatsForAdminDTO;
        if (! $dto->user?->counsellor?->is($dto->counsellor)) {
            AdminAuthority::refuseIfCaredForBy($dto->user, $dto->counsellor);

            if (! AdminAuthority::overCounsellor($dto->user, $dto->counsellor)) {
                return [];
            }
        }

        return new AdminCounsellorStatsResource($getCounsellorStatsForAdminDTO->counsellor);
    }

    // SCRUM-113: ranked by the viewer's saved preferences, in a seeded order for the visit.
    public function getRandomCounsellors(?User $user, mixed $seed = null)
    {
        $seed = PreferenceRanking::seed($seed);

        $query = Counsellor::query();

        $query->when($user, function ($query) use ($user) {
            $query->whereNot('user_id', $user->id);
        });

        $query->whereNotSuspended();
        // CounsellorCardResource reads ->avatar, ->cover and ->profession. TT-7.11f/SCRUM-476: no star rows any more --
        // it sends no counts, so every star of every counsellor on the page is no longer loaded.
        $query->with(['avatarFile', 'coverFile', 'profession']);

        PreferenceRanking::apply($query, PreferenceMatch::forUser($user), $seed);

        return $query->paginate(PaginationEnum::preferencesPagination->value)->appends(['seed' => $seed]);
    }
}
