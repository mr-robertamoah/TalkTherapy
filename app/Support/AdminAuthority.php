<?php

namespace App\Support;

use App\Enums\OrganizationMemberStatusEnum;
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

    // SCRUM-587 (M3): an admin power over a counsellor (verify, revoke, recognise, waive fees, pay out, edit, delete...).
    // True when $user may use it; throws the "client of this counsellor" refusal for an administrator a counsellor is
    // caring for (or caring for a ward) right now; false for anyone else -- not an administrator, no counsellor, or one
    // of their own (or a ward's) counsellor profiles, which a caller treats as the counsellor acting for themselves or
    // refuses as it would anyone.
    public static function mayActOnCounsellor(?User $user, Counsellor|int|null $counsellor): bool
    {
        if (! $user?->isAdmin() || $counsellor === null) {
            return false;
        }

        $id = (int) ($counsellor instanceof Counsellor ? $counsellor->getKey() : $counsellor);

        if (in_array($id, AdminInvolvement::careCounsellorIds($user), true)) {
            throw AdminInvolvedException::counsellor();
        }

        return ! in_array($id, AdminInvolvement::counsellorIds($user), true);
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
    // platform administrator doesn't use their powers on one they (or a ward) run as an organisation administrator or
    // belong to as a member -- its bill, its suspension, its payout account or payouts. Refused with its own message.
    public static function refuseIfOwnOrganization(User $admin, ?Organization $organization): void
    {
        if (! $organization) {
            return;
        }

        $people = AdminInvolvement::people($admin);
        $runs = $organization->admins()->whereIn('users.id', $people)->exists();
        $belongs = $organization->members()->whereIn('user_id', $people)->where('status', OrganizationMemberStatusEnum::active->value)->exists();

        if ($runs || $belongs) {
            throw AdminInvolvedException::organisation();
        }
    }

    // SCRUM-587 (M3): for a check that already keeps everyone else off (their own profile, a super administrator's...):
    // refuses an administrator a counsellor is caring for (or caring for a ward), with the "client of this counsellor"
    // message.
    public static function refuseIfCaredForBy(?User $user, Counsellor|int|null $counsellor): void
    {
        if (self::keptOffCounsellor($user, $counsellor)) {
            throw AdminInvolvedException::counsellor();
        }
    }

    // SCRUM-587 (M3): whether $viewer is an administrator kept off $counsellor because the counsellor is caring for them
    // or a ward -- for lists to mark the row "involved" and offer no admin actions (the server refuses them anyway).
    public static function keptOffCounsellor(?User $viewer, Counsellor|int|null $counsellor): bool
    {
        if (! $viewer?->isAdmin() || $counsellor === null) {
            return false;
        }

        $id = (int) ($counsellor instanceof Counsellor ? $counsellor->getKey() : $counsellor);

        return in_array($id, AdminInvolvement::careCounsellorIds($viewer), true);
    }

    // SCRUM-587 (M3): an admin power over a person's account (edit, delete, reset their two-factor sign-in...). Throws for
    // an administrator acting on a ward ("someone in your care"), or on the account of a counsellor caring for them;
    // otherwise whether $user is an administrator. Their own account is left to the caller's own rules.
    public static function mayActOnPerson(?User $user, ?User $person): bool
    {
        if (! $user?->isAdmin() || ! $person) {
            return false;
        }

        if (! $person->is($user) && in_array((int) $person->id, AdminInvolvement::people($user), true)) {
            throw AdminInvolvedException::person();
        }

        $profile = Counsellor::withTrashed()->where('user_id', $person->id)->value('id');
        if ($profile !== null && in_array((int) $profile, AdminInvolvement::careCounsellorIds($user), true)) {
            throw AdminInvolvedException::counsellor();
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

    private static function wardIds(User $admin): Collection
    {
        return collect(AdminInvolvement::people($admin))->reject(fn (int $id) => $id === (int) $admin->id)->values();
    }
}
