<?php

namespace App\Support;

use App\Models\Counsellor;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Support\Collection;

// SCRUM-587: whether an administrator acts AS AN ADMINISTRATOR on something -- the one rule every admin power over a
// therapy, group, session or counsellor goes through, so an administrator can also be a client without overseeing their
// own care. Anywhere a check used to say "or an administrator", it asks this instead; an administrator who is involved
// gets exactly what a client (or guardian) gets there -- the normal refusal, never a hint that there is an admin path.
final class AdminAuthority
{
    // An administrator not involved in $subject's oversight (TherapyTrait::involvesInOversight: a participant, a former
    // group member or counsellor, a guardian of its client or of any member). A session or a case discussion answers for
    // its therapy or group (deleted too). Fails closed: no subject, or one whose therapy can't be found, is never overseen.
    public static function over(User $admin, Therapy|GroupTherapy|Session|Discussion|null $subject): bool
    {
        if (! $admin->isAdmin()) {
            return false;
        }

        $viaFor = $subject instanceof Session || $subject instanceof Discussion;
        [$type, $id] = $viaFor ? [$subject->for_type, $subject->for_id] : [$subject ? $subject::class : null, $subject?->getKey()];
        if (! in_array($type, [Therapy::class, GroupTherapy::class], true) || ! $id) {
            return false;
        }

        // Keyed by the therapy or group, so a list of its sessions asks once.
        return AdminInvolvement::remember("over:{$admin->id}:{$type}:{$id}", function () use ($admin, $subject, $viaFor) {
            $care = $viaFor ? self::careOf($subject) : $subject;

            return $care !== null && ! $care->involvesInOversight($admin, self::wardIds($admin));
        });
    }

    // An administrator acting on a counsellor (verification, recognition, suspension, payouts, their account...): never on
    // a counsellor profile of their own or a ward's (AdminInvolvement::counsellorIds), nor on one caring for them or a
    // ward right now (AdminInvolvement::careCounsellorIds -- the lock lifts once that care has ended).
    public static function overCounsellor(User $admin, Counsellor|int $counsellor): bool
    {
        if (! $admin->isAdmin()) {
            return false;
        }

        $id = (int) ($counsellor instanceof Counsellor ? $counsellor->getKey() : $counsellor);

        return ! in_array($id, AdminInvolvement::counsellorIds($admin), true)
            && ! in_array($id, AdminInvolvement::careCounsellorIds($admin), true);
    }

    // Tests only: forget every memoised answer (AdminInvolvement's too), as a new request would.
    public static function forgetAll(): void
    {
        AdminInvolvement::forgetAll();
    }

    private static function careOf(Session|Discussion $subject): Therapy|GroupTherapy|null
    {
        if ($subject->relationLoaded('for') && $subject->for) {
            return $subject->for;
        }

        return $subject->for_type::withTrashed()->find($subject->for_id);
    }

    private static function wardIds(User $admin): Collection
    {
        return collect(AdminInvolvement::people($admin))->reject(fn (int $id) => $id === (int) $admin->id)->values();
    }
}
