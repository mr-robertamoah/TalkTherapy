<?php

namespace App\Actions\Guardianship;

use App\Actions\Action;
use App\Models\Guardianship;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;

// SCRUM-574 (SCRUM-573 refactor): the one place a Guardianship row is made -- accepting a guardianship request
// (RespondToGuardianshipRequestAction), using a guardianship link (PerformGuardianshipLinkAction) and, next, an
// administrator linking a guardian directly (SCRUM-573 M4).
//
// SCRUM-288: under the ward's lock, with locking reads (HandleGuardianRestoredAction::around()), so a paused ward is
// told once that their therapies have started again. $check runs first under that lock (a caller's own eligibility
// re-check). The existence check is a courtesy for the common (sequential) case -- the guardianship(guardian_id,
// ward_id) unique index (SCRUM-99) is what actually prevents a duplicate row, and a clash with it is the same "already
// there" (null) as the check.
class CreateGuardianshipAction extends Action
{
    /**
     * @param  (Closure(): void)|null  $check
     * @return Guardianship|null the new row, or null when $guardian already is the ward's guardian
     */
    public function execute(User $guardian, User $ward, ?Closure $check = null): ?Guardianship
    {
        try {
            return HandleGuardianRestoredAction::new()->around($ward, HandleGuardianRestoredAction::GUARDIANSHIP_CREATED, function () use ($guardian, $ward, $check) {
                if ($check) {
                    $check();
                }

                if ($ward->guardians()->where('guardian_id', $guardian->id)->sharedLock()->first(['id'])) {
                    return null;
                }

                // TT-4.10a/SCRUM-290: captured once, here, from the ward's OWN live isAdult() at this exact moment. See
                // the column's own migration for why this must be stable regardless of a later dob edit.
                return $ward->guardians()->create([
                    'guardian_id' => $guardian->id,
                    'ward_was_minor_at_creation' => ! $ward->isAdult(),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}
