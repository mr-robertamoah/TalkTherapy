<?php

namespace App\Actions\AccountSetup;

use App\Actions\Action;
use App\Models\User;
use App\Support\AdminSearch;

// SCRUM-575 (SCRUM-573 M2): the people picker behind the super administrator's account setup forms (make counsellor,
// link guardian). At most LIMIT matches by name, username or email, never the searcher themself (closed accounts are
// soft-deleted, so already out). Each match says only what the picker shows -- name, @username, a role and an age
// band (SCRUM-577: and whether they are still waiting for their invite, and whether their date of birth was verified)
// -- never the date of birth or the email address it may have matched on.
class SearchPeopleForSetupAction extends Action
{
    public const LIMIT = 10;

    public const ROLES = ['any', 'adult', 'minor', 'counsellor_candidate', 'guardian_candidate'];

    public function execute(User $searcher, string $term, string $role = 'any'): array
    {
        // dob only for the age band (never returned); anonymised_at because the name accessor reads it. SCRUM-576: whether
        // they are still waiting to use an invite, worked out in SQL (User::AWAITING_INVITE_SQL) so nothing it reads is
        // loaded.
        $query = User::query()
            // dob_verified_at only as a yes/no (SCRUM-577: "Link guardian" warns before replacing a verified date).
            ->select(['id', 'firstName', 'lastName', 'otherNames', 'username', 'dob', 'dob_verified_at', 'anonymised_at'])
            ->addSelectInvitePending()
            ->whereKeyNot($searcher->id)
            ->whereNull('anonymised_at')
            // 'guardian' only for a guardianship whose ward's account still exists (not closed).
            ->withExists(['administrator', 'counsellor', 'wards' => fn ($q) => $q->whereHas('ward')])
            ->orderBy('firstName')
            ->orderBy('lastName')
            ->orderBy('id')
            ->limit(self::LIMIT);

        AdminSearch::person($query, $term, withEmail: true);

        match ($role) {
            'adult' => $query->whereAdult(),
            // Under 18 the way isAdult() counts it (no date of birth counts too). Never an administrator: the
            // missing-guardian rules don't apply to them, so they are no one's ward.
            'minor' => $query->whereNotAdult()->whereDoesntHave('administrator'),
            // An adult who isn't (and never was -- a deleted counsellor profile still holds the row) a counsellor,
            // not an administrator, with no suspension of either kind in force.
            'counsellor_candidate' => $query->whereAdult()
                ->whereDoesntHave('administrator')
                ->whereDoesntHave('counsellor', fn ($q) => $q->withTrashed())
                ->whereDoesntHave('suspensions', fn ($q) => $q->active()),
            // An adult, not an administrator, with no account suspension in force (the admin-path guardian rule;
            // an unverified email is allowed -- SCRUM-573 decision).
            'guardian_candidate' => $query->whereAdult()
                ->whereDoesntHave('administrator')
                ->whereNotAccountSuspended(),
            default => null,
        };

        return $query->get()->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'role' => $this->role($user),
            'age_band' => $user->ageBand(),
            // SCRUM-576: whether they are still waiting to use an invite (the yes/no only) -- "Add counsellor" and
            // (SCRUM-577) "Link guardian" warn about it.
            'invite_pending' => (bool) $user->invite_pending,
            'dob_verified' => ! is_null($user->dob_verified_at),
        ])->all();
    }

    // One label, the most significant first.
    private function role(User $user): string
    {
        return match (true) {
            $user->administrator_exists => 'admin',
            $user->counsellor_exists => 'counsellor',
            $user->wards_exists => 'guardian',
            default => 'user',
        };
    }
}
