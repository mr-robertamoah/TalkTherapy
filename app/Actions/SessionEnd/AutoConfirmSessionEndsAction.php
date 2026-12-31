<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SettingsEnum;
use App\Models\PlatformSetting;
use App\Models\Session;
use App\Notifications\SessionEndOutcomeNotification;
use App\Services\SessionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

// SCRUM-558 (the user's decision: confirm automatically, with a review for what can't be): hourly, every session whose
// end waits for the other side's confirmation (HELD_CONFIRMATION) -- not a quick help chat's (its help actions end it),
// not one with an open review (an administrator decides that one).
//  - Asked for more than session_end_auto_confirm_hours ago: confirmed by the platform (SessionService::
//    confirmEndOnBehalfOfPlatform -- billed and starred once, as if the other side had confirmed it), and everyone in it
//    (guardians of a minor too: Session::peopleToldAboutItsEnd) is told it was confirmed automatically. Except when it
//    must not be billed without a person -- its therapy can't go on (TherapyTrait::canProceed: a suspended counsellor,
//    a minor paused for a missing guardian: cannot_proceed), or whoever asked, or everyone who could confirm it, has no
//    account any more (party_gone). Those go to an administrator (SendSessionEndToReviewAction). All of it is decided
//    again under the session's row lock, so what changed meanwhile counts.
//  - Within session_end_reminder_hours of that, not yet reminded: one reminder, to the side that has to confirm it.
//  - Waiting with no request time (it waited before this shipped): ended within session_end_backlog_days -- a fresh window
//    from now, and its people are told the deadline; older -- an administrator's review (backlog), never billed blindly.
// One session failing never stops the rest (logged). While limits.session_end_auto_confirm_enabled is off it does
// nothing but note when it was first seen off; the first run after it is switched back on gives every session whose
// window lapsed (or nearly) meanwhile a fresh window -- never a burst of confirmations.
class AutoConfirmSessionEndsAction extends Action
{
    public function execute(): void
    {
        if (! config('limits.session_end_auto_confirm_enabled')) {
            PlatformSetting::query()->firstOrCreate(['key' => SettingsEnum::sessionEndAutoConfirmPausedAt->value], ['value' => now()->toIso8601String()]);

            return;
        }

        $this->resumeAfterPause();

        $hours = (int) config('limits.session_end_auto_confirm_hours');
        $remindFrom = now()->subHours(max(0, $hours - (int) config('limits.session_end_reminder_hours')));
        $dueFrom = now()->subHours($hours);

        Session::query()
            ->where('status', SessionStatusEnum::held_confirmation->value)
            ->where('is_help_chat', false)
            ->whereDoesntHave('endReviews', fn (Builder $query) => $query->open())
            ->where(fn (Builder $query) => $query
                ->whereNull('end_requested_at')
                ->orWhere('end_requested_at', '<=', $dueFrom)
                ->orWhere(fn (Builder $query) => $query->where('end_requested_at', '<=', $remindFrom)->whereNull('end_reminded_at')))
            ->lazyById(100)
            ->each(function (Session $session) {
                try {
                    $this->handle($session);
                } catch (Throwable $exception) {
                    report($exception);
                    Log::error('A session end could not be confirmed automatically.', ['session_id' => $session->id]);
                }
            });
    }

    private function handle(Session $session): void
    {
        if (! $session->end_requested_at) {
            $this->backlog($session);

            return;
        }

        if (now()->greaterThanOrEqualTo($session->end_requested_at->copy()->addHours((int) config('limits.session_end_auto_confirm_hours')))) {
            $this->confirmOrReview($session);

            return;
        }

        $this->remind($session);
    }

    // Under the lock: still due, and nothing that sends it to an administrator -- then confirmed; or sent to review.
    private function confirmOrReview(Session $session): void
    {
        $reason = null;
        $confirmed = SessionService::new()->confirmEndOnBehalfOfPlatform($session, function (Session $locked) use (&$reason) {
            if (! $locked->end_requested_at || now()->lessThan($locked->end_requested_at->copy()->addHours((int) config('limits.session_end_auto_confirm_hours')))) {
                return false;
            }

            $reason = self::reviewReason($locked);

            return $reason === null;
        });

        if ($reason) {
            SendSessionEndToReviewAction::new()->execute($session, $reason);

            return;
        }

        if ($confirmed) {
            Notification::send($confirmed->peopleToldAboutItsEnd(), new SessionEndOutcomeNotification($confirmed, SessionEndOutcomeNotification::AUTO_CONFIRMED));
        }
    }

    // Why the platform mustn't confirm it by itself, or null: whoever asked is gone, nobody left can confirm it (the
    // confirming side's accounts are all gone), or its therapy can't go on.
    private static function reviewReason(Session $session): ?SessionEndReviewReasonEnum
    {
        $asker = EnsureConfirmedByAnotherPersonAction::askerOf($session);

        if (! $asker || $asker->trashed()) {
            return SessionEndReviewReasonEnum::partyGone;
        }

        // Before who could confirm it: a paused minor client isn't among those (Session::peopleToldAboutItsEnd), and the
        // pause is the reason.
        $for = $session->for;
        if (! $for || ! $for->canProceed()) {
            return SessionEndReviewReasonEnum::cannotProceed;
        }

        $confirmers = $session->peopleToldAboutItsEnd($asker)
            ->filter(fn ($person) => EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $person));

        return $confirmers->isEmpty() ? SessionEndReviewReasonEnum::partyGone : null;
    }

    // Once, to whoever has to confirm it (the other side of whoever asked, their guardians too).
    private function remind(Session $session): void
    {
        $reminded = SessionService::new()->withSessionLock($session, function (Session $locked) {
            if ($locked->status !== SessionStatusEnum::held_confirmation->value || ! $locked->end_requested_at || $locked->end_reminded_at
                || $locked->endReviews()->open()->exists()) {
                return null;
            }

            $locked->update(['end_reminded_at' => now()]);

            return $locked;
        });

        if (! $reminded) {
            return;
        }

        $asker = EnsureConfirmedByAnotherPersonAction::askerOf($reminded);

        Notification::send($reminded->peopleToldAboutItsEnd($asker), new SessionEndOutcomeNotification($reminded, SessionEndOutcomeNotification::REMINDER, $reminded->endDeadline()));
    }

    // A session waiting since before end_requested_at existed.
    private function backlog(Session $session): void
    {
        $recent = $session->end_time && $session->end_time->greaterThanOrEqualTo(now()->subDays((int) config('limits.session_end_backlog_days')));

        if (! $recent) {
            SendSessionEndToReviewAction::new()->execute($session, SessionEndReviewReasonEnum::backlog);

            return;
        }

        $started = SessionService::new()->withSessionLock($session, function (Session $locked) {
            if ($locked->status !== SessionStatusEnum::held_confirmation->value || $locked->end_requested_at) {
                return null;
            }

            $locked->update(['end_requested_at' => now(), 'end_reminded_at' => null]);

            return $locked;
        });

        if ($started) {
            Notification::send($started->peopleToldAboutItsEnd(), new SessionEndOutcomeNotification($started, SessionEndOutcomeNotification::REMINDER, $started->endDeadline()));
        }
    }

    // The first run after the switch is back on: every session whose window lapsed while it was off -- or would lapse
    // before its reminder could go out -- starts a fresh one now (its reminder comes again, before the new deadline). The
    // restart and the marker's removal are one transaction, so a failure leaves the marker for the next run. Their old
    // end_requested_at is overwritten, so the sessions' ids are logged.
    // Caveats (documentation/operations): the marker is written by this job's own run while the switch is off -- off for
    // less than an hour (no run saw it) or with the scheduler down meanwhile leaves no marker, and lapsed sessions are
    // then confirmed on the next run. The switch is read from each process's config: with servers that disagree, the
    // marker and the confirmations follow whichever runs the scheduler.
    private function resumeAfterPause(): void
    {
        $paused = PlatformSetting::query()->where('key', SettingsEnum::sessionEndAutoConfirmPausedAt->value)->first();
        if (! $paused) {
            return;
        }

        $hours = (int) config('limits.session_end_auto_confirm_hours');
        $restarted = DB::transaction(function () use ($paused, $hours) {
            $ids = Session::query()
                ->where('status', SessionStatusEnum::held_confirmation->value)
                ->whereNotNull('end_requested_at')
                ->where('end_requested_at', '<=', now()->subHours(max(0, $hours - (int) config('limits.session_end_reminder_hours'))))
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($ids !== []) {
                Session::query()->whereKey($ids)->update(['end_requested_at' => now(), 'end_reminded_at' => null]);
            }

            $paused->delete();

            return $ids;
        });

        Log::info('Automatic session end confirmation is back on: waiting sessions got a fresh window.', ['paused_since' => $paused->value, 'sessions' => count($restarted), 'session_ids' => $restarted]);
    }
}
