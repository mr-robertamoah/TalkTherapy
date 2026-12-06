<?php

namespace App\Actions\Guardianship;

use App\Actions\Action;
use App\Actions\Therapy\CloseWardTherapiesToOffersAction;
use App\Actions\Video\RemovePersonFromLiveCallsAction;
use App\Enums\SuspensionScopeEnum;
use App\Events\GuardianAccessChangedEvent;
use App\Jobs\HandleGuardianLossJob;
use App\Models\Guardianship;
use App\Models\Suspension;
use App\Models\User;
use App\Support\BestEffort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// SCRUM-288: a minor has just been left with no active guardian. Their therapies stay open and their
// sessions stay booked (Q2); every write is refused by the live check (EnsureMinorHasActiveGuardianAction).
//
// The decision that they have just become paused is the caller's, made once under the ward's row
// lock with locking reads -- RemoveGuardianFromWardAction (a guardian stops counting), or around()
// here (SCRUM-382: a date of birth change, which can make an adult a minor) -- so two changes at
// once announce it once. schedule() then queues the outbound work (SCRUM-382: a guardian with many
// wards would otherwise make a Daily call per ward inside the request) to run after the commit
// (HandleGuardianLossJob), and execute() does it, each step best effort and logged:
//  - takes them out of live calls (RemovePersonFromLiveCallsAction's GUARDIAN_LOSS policy: a 1:1
//    room ends for both, in a group only they leave), retried from the queue when it can't be done now;
//  - tells their open pages and the people involved (AnnounceGuardianAccessChangeAction), only when
//    they have an open therapy or group;
//  - SCRUM-500: switches "open to offers" off on their therapies (CloseWardTherapiesToOffersAction), first.
// Nothing happens if they have a guardian again (or are an adult) by the time it runs.
class HandleGuardianLossAction extends Action
{
    public const DOB_CHANGED = 'dob_changed';

    // SCRUM-502: a guardian's date of birth change made them a minor, so they stopped counting (around()).
    public const GUARDIAN_DOB_CHANGED = 'guardian_dob_changed';

    // guardians:announce-existing-pauses (accounts already paused before this ran on every path).
    public const EXISTING_PAUSE = 'existing_pause';

    // SCRUM-381: a safeguarding exception ran out (SafeguardingExceptionService), or a super
    // administrator ended it early (EndSafeguardingExceptionAction), with still no guardian.
    public const SAFEGUARDING_EXCEPTION_EXPIRED = 'safeguarding_exception_expired';

    public const SAFEGUARDING_EXCEPTION_ENDED = 'safeguarding_exception_ended';

    // Queues the work, after the caller's transaction commits (at once when there is none).
    public function schedule(int $wardId, string $trigger): void
    {
        HandleGuardianLossJob::dispatch($wardId, $trigger)->afterCommit();
    }

    // SCRUM-502 (security review M1): how many times a date of birth edit made by the person or an administrator (no outer
    // transaction) is tried when MySQL picks it as a deadlock victim -- see handleWards().
    public const DOB_EDIT_ATTEMPTS = 3;

    /**
     * SCRUM-382: a change to $user that may make them paused without a guardian going (their date
     * of birth). In one transaction: locks their row, reads (locking reads) whether they are paused,
     * makes the change, re-reads, and schedules the loss handling only when it took them from not
     * paused to paused. SCRUM-502: when the change takes them across 18 (either way), the same for
     * each of their wards (handleWards()), since it makes them stop, or start again, counting as a
     * guardian. $attempts only applies when this is the outermost transaction (Laravel never retries
     * a nested one); $change must then be safe to run again (saveDobEdit()).
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public function around(User $user, string $trigger, callable $change, int $attempts = 1): mixed
    {
        return DB::transaction(function () use ($user, $trigger, $change) {
            $before = User::query()->whereKey($user->id)->lockForUpdate()->first();
            $wasPaused = $before?->isPausedForMissingGuardian(fresh: true);

            $result = $change();

            $after = User::query()->whereKey($user->id)->lockForUpdate()->first();

            if ($before && ! $wasPaused && $after?->isPausedForMissingGuardian(fresh: true)) {
                $this->schedule($after->id, $trigger);
            }

            if ($before && $after && $before->isAdult() !== $after->isAdult()) {
                $this->handleWards($after, becameMinor: $before->isAdult());
            }

            return $result;
        }, $attempts);
    }

    // SCRUM-502 (security review M1): saves a dirty date of birth edit on $user (with whatever else is dirty) through
    // around(), retried on a deadlock. A retry runs after the rollback, when the first attempt's save() has already marked
    // the model clean, so each attempt first puts the model back to its unsaved state -- otherwise the retry would save
    // nothing and the edit would be lost while the request still reports success.
    public function saveDobEdit(User $user): void
    {
        $original = $user->getRawOriginal();
        $edited = $user->getAttributes();

        $this->around($user, self::DOB_CHANGED, fn () => $user->setRawAttributes($original, true)->setRawAttributes($edited)->save(), self::DOB_EDIT_ATTEMPTS);
    }

    // SCRUM-502: $guardian's date of birth has just crossed 18, so they stopped ($becameMinor) or started again counting as a
    // guardian (only an adult does, Guardianship::scopeActive()). For each ward, as the other paths do it: newly paused ->
    // the loss handling, queued (schedule(), as RemoveGuardianFromWardAction); paused no longer -> the restore notices
    // after commit (HandleGuardianRestoredAction::execute(), as the suspension expiry sweep). A guardian who stops counting
    // also stops covering a minor's group-call consent, so a ward still covered is re-checked in their live calls, as a
    // guardian's suspension does (another guardian's consent keeps them in).
    //
    // Only a change that crosses 18 gets here, so no other date of birth edit touches the wards' rows. The wards' state
    // before the change is worked out rather than read beforehand, since nothing but this guardian changed and their row
    // has been locked throughout: when they stop counting, a ward was covered before exactly when this guardian counted
    // then (not account-suspended); when they count again, a ward was paused before exactly when it is paused without
    // them now (exceptGuardianIds). Every read is a locking read.
    //
    // Lock order: this takes the guardian's row, then the wards' rows in id order (Guardianship::lockedWardsOf()), as a
    // guardian's suspension, its lifting and expiry and account deletion do. Paths deciding about one ward
    // (RemoveGuardianFromWardAction, a guardianship link or request accepted) lock the ward, then read its guardians'
    // rows with a shared lock -- the other way round, so the two at once can deadlock. MySQL then rolls one back; the
    // person's own and an administrator's edits are retried (saveDobEdit()), an approval rolls back with its request
    // (the approver tries again). Rare: only a guardian's date of birth crossing 18 at the same moment as a change to
    // one of their wards' guardians.
    private function handleWards(User $guardian, bool $becameMinor): void
    {
        $wards = Guardianship::lockedWardsOf($guardian);

        if ($wards->isEmpty()) {
            return;
        }

        $countedBefore = $becameMinor && ! Suspension::query()->where('user_id', $guardian->id)->active()
            ->covering(SuspensionScopeEnum::account)->sharedLock()->exists();

        $wards->each(function (User $ward) use ($guardian, $becameMinor, $countedBefore) {
            if ($becameMinor) {
                if (! $countedBefore) {
                    return;
                }

                if ($ward->isPausedForMissingGuardian(fresh: true)) {
                    $this->schedule($ward->id, self::GUARDIAN_DOB_CHANGED);
                } else {
                    DB::afterCommit(fn () => rescue(fn () => RemovePersonFromLiveCallsAction::new()->execute($ward, RemovePersonFromLiveCallsAction::VIDEO_CONSENT_WITHDRAWN), report: true));
                }

                return;
            }

            $countsNow = $ward->activeGuardianships(lock: true)->where('guardianship.guardian_id', $guardian->id)->exists();

            if ($countsNow && $ward->isPausedForMissingGuardian(exceptGuardianIds: [$guardian->id])) {
                DB::afterCommit(fn () => HandleGuardianRestoredAction::new()->execute($ward, true, HandleGuardianRestoredAction::GUARDIAN_DOB_CHANGED));
            }
        });
    }

    public function execute(User $ward, string $trigger): void
    {
        $ward = User::query()->find($ward->id);

        if (! $ward || ! $ward->isPausedForMissingGuardian(fresh: true)) {
            return;
        }

        // SCRUM-500 (review M1): offers on their therapies switch off, pending ones closed. First, and best effort like the
        // rest (offers are refused by Therapy::acceptsOffersFrom() meanwhile anyway: it needs an active guardian).
        $closedToOffers = BestEffort::attempt(
            fn () => CloseWardTherapiesToOffersAction::new()->execute($ward),
            'guardian-loss-close-offers',
            ['ward' => $ward->id],
        ) ?? 0;

        $open = GetWardOpenTherapiesAction::new()->execute($ward);
        $removedFrom = BestEffort::attempt(
            fn () => RemovePersonFromLiveCallsAction::new()->execute($ward, RemovePersonFromLiveCallsAction::GUARDIAN_LOSS),
            'guardian-loss-live-call-removal',
            ['ward' => $ward->id],
        ) ?? 0;

        if (GetWardOpenTherapiesAction::new()->hasAny($open)) {
            AnnounceGuardianAccessChangeAction::new()->execute($ward, $open, GuardianAccessChangedEvent::PAUSED);
        }

        Log::info('guardian_access.paused', [
            'ward' => $ward->id,
            'trigger' => $trigger,
            'therapies' => $open['therapies']->count(),
            'groups' => $open['groups']->count(),
            'video_rooms_left' => $removedFrom,
            'therapies_closed_to_offers' => $closedToOffers,
        ]);
    }
}
