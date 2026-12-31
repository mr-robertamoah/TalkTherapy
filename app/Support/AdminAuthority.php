<?php

namespace App\Support;

use App\Exceptions\AdminInvolvedException;
use App\Models\Counsellor;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Organization;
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

        // Not even among the therapies or groups they might be involved in (AdminInvolvement's SQL superset, read once a
        // request): overseen, with nothing loaded -- a list of rows about other people's care asks no query per row. Only
        // for a therapy or group known to exist (passed in, or a session's or discussion's loaded `for`): one that can't
        // be found still fails closed below.
        $exists = ! $viaFor || ($subject->relationLoaded('for') && $subject->for);
        if ($exists && ! in_array((int) $id, AdminInvolvement::careSubjectIds($admin, $type), true)) {
            return true;
        }

        // Keyed by the therapy or group, so a list of its sessions asks once.
        return AdminInvolvement::remember("over:{$admin->id}:{$type}:{$id}", function () use ($admin, $subject, $viaFor) {
            $care = $viaFor ? self::careOf($subject) : $subject;

            return $care !== null && ! $care->involvesInOversight($admin, self::wardIds($admin));
        });
    }

    // THE CHECK for an admin power over a counsellor (verification, recognition, fee waivers, pricing, payouts, their
    // profile...): an administrator, and the counsellor is neither a profile of their own or a ward's
    // (AdminInvolvement::counsellorIds) nor caring for them or a ward right now (careCounsellorIds -- the lock lifts once
    // that care has ended). Callers that let a counsellor act for themselves check that first; callers that should say
    // why an administrator is refused call refuseIfCaredForBy() (THE GUARD) before this.
    public static function overCounsellor(?User $admin, Counsellor|int|null $counsellor): bool
    {
        if (! $admin?->isAdmin() || $counsellor === null) {
            return false;
        }

        $id = self::counsellorId($counsellor);

        return ! in_array($id, AdminInvolvement::counsellorIds($admin), true)
            && ! in_array($id, AdminInvolvement::careCounsellorIds($admin), true);
    }

    // SCRUM-587 (M3, F2): an admin power over a guardianship -- never one where they, or a ward, is the guardian or the
    // ward.
    public static function overGuardianship(User $admin, ?Guardianship $guardianship): bool
    {
        if (! $admin->isAdmin() || ! $guardianship) {
            return false;
        }

        $people = AdminInvolvement::people($admin);

        return ! in_array((int) $guardianship->guardian_id, $people, true) && ! in_array((int) $guardianship->ward_id, $people, true);
    }

    // SCRUM-587 (M3, F3): an admin power over a link -- judged on what it is for: a therapy, group or discussion they
    // oversee (over()), a guardianship not of theirs (overGuardianship()), a person not in their care. Anything else (an
    // organisation's self-apply link) is no one's care. Nothing to judge (its subject is gone): fails closed.
    public static function overLinkSubject(User $admin, mixed $for): bool
    {
        return match (true) {
            ! $admin->isAdmin(), $for === null => false,
            $for instanceof Therapy, $for instanceof GroupTherapy, $for instanceof Session, $for instanceof Discussion => self::over($admin, $for),
            $for instanceof Guardianship => self::overGuardianship($admin, $for),
            $for instanceof User => ! in_array((int) $for->id, AdminInvolvement::people($admin), true),
            default => true,
        };
    }

    // SCRUM-587 (M3, the decision for organisation billing and payouts): an organisation isn't anyone's care, but a
    // platform administrator doesn't use their powers on one they (or a ward) run, belong to as an active member, or work
    // with through an active affiliation of their own or a ward's counsellor profile (AdminInvolvement::organizationIds)
    // -- its bill, its suspension, its payout account, its payouts, its verification. Refused with its own message.
    public static function refuseIfOwnOrganization(?User $admin, Organization|int|null $organization): void
    {
        if (! $admin || $organization === null) {
            return;
        }

        $id = (int) ($organization instanceof Organization ? $organization->getKey() : $organization);

        if (in_array($id, AdminInvolvement::organizationIds($admin), true)) {
            throw AdminInvolvedException::organisation();
        }
    }

    // THE GUARD (SCRUM-587, M3): an administrator a counsellor is caring for (or caring for a ward) is refused with the
    // "client of this counsellor" message -- before overCounsellor(), or where another rule already keeps everyone else
    // off (their own profile, a super administrator's...).
    public static function refuseIfCaredForBy(?User $user, Counsellor|int|null $counsellor): void
    {
        if (self::caredForBy($user, $counsellor)) {
            throw AdminInvolvedException::counsellor();
        }
    }

    // Whether $viewer is an administrator $counsellor is caring for (or caring for a ward) right now -- the guard's own
    // question, and what lists mark "involved" (they offer no admin actions on that counsellor).
    public static function caredForBy(?User $viewer, Counsellor|int|null $counsellor): bool
    {
        if (! $viewer?->isAdmin() || $counsellor === null) {
            return false;
        }

        return in_array(self::counsellorId($counsellor), AdminInvolvement::careCounsellorIds($viewer), true);
    }

    // SCRUM-587 (M3 re-check): for a counsellor's admin rows and documents -- an administrator kept off $counsellor who
    // isn't that counsellor themselves: one caring for them or a ward, or a ward's own counsellor profile (not
    // overCounsellor()). Their own profile is left to the owner's view.
    public static function involvedWithCounsellor(?User $viewer, Counsellor $counsellor): bool
    {
        return (bool) $viewer?->isAdmin()
            && (int) $counsellor->user_id !== (int) $viewer->id
            && ! self::overCounsellor($viewer, $counsellor);
    }

    // SCRUM-587 (M3): an admin power over a person's account (edit, delete, reset their two-factor sign-in...). Throws for
    // a party of theirs (AdminInvolvement's party rule): the account of a counsellor caring for them ("client of this
    // counsellor"), or a ward's ("someone in your care"). Otherwise whether $user is an administrator; their own account
    // is left to the caller's own rules.
    public static function mayActOnPerson(?User $user, ?User $person): bool
    {
        if (! $user?->isAdmin() || ! $person) {
            return false;
        }

        if ($person->is($user)) {
            return true;
        }

        if (in_array((int) $person->id, AdminInvolvement::careCounsellorUserIds($user), true)) {
            throw AdminInvolvedException::counsellor();
        }

        if (AdminInvolvement::isParty($user, User::class, $person->id)) {
            throw AdminInvolvedException::person();
        }

        return true;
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

    private static function counsellorId(Counsellor|int $counsellor): int
    {
        return (int) ($counsellor instanceof Counsellor ? $counsellor->getKey() : $counsellor);
    }

    private static function wardIds(User $admin): Collection
    {
        return collect(AdminInvolvement::people($admin))->reject(fn (int $id) => $id === (int) $admin->id)->values();
    }
}
