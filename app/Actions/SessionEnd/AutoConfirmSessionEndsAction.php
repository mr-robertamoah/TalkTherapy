<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\SessionEndOutcomeNotification;
use App\Services\SessionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

// SCRUM-558 (the user's decision: confirm automatically, with a review for what can't be): hourly, every session whose
// end waits for the other side's confirmation (HELD_CONFIRMATION) -- not a quick help chat's (its help actions end it),
// not one with an open review (an administrator decides that one).
//  - Asked for more than session_end_auto_confirm_hours ago: confirmed by the platform (SessionService::
//    confirmEndOnBehalfOfPlatform -- billed and starred once, as if the other side had confirmed it), and everyone in it
//    is told it was confirmed automatically. Except when it must not be billed without a person: its therapy can't go on
//    (its counsellor is suspended, or its client -- a group's member -- is a minor paused for a missing guardian:
//    cannot_proceed), or whoever asked has no account any more (asker_gone) -- those go to an administrator
//    (SendSessionEndToReviewAction).
//  - Within session_end_reminder_hours of that: one reminder, to the side that has to confirm it (end_reminded_at).
//  - Waiting with no request time (it waited before this shipped): ended within session_end_backlog_days -- a fresh window
//    from now, and its people are told the deadline; older -- an administrator's review (backlog), never billed blindly.
// Each session is decided under its row lock against itself as it is now, so a person confirming, stepping it back or
// disputing it at the same moment wins (or is waited for). One failing never stops the rest (logged). Nothing at all
// while limits.session_end_auto_confirm_enabled is off.
class AutoConfirmSessionEndsAction extends Action
{
    public function execute(): void
    {
        if (! config('limits.session_end_auto_confirm_enabled')) {
            return;
        }

        $hours = (int) config('limits.session_end_auto_confirm_hours');
        $remindFrom = now()->subHours(max(0, $hours - (int) config('limits.session_end_reminder_hours')));

        Session::query()
            ->where('status', SessionStatusEnum::held_confirmation->value)
            ->where('is_help_chat', false)
            ->whereDoesntHave('endReviews', fn (Builder $query) => $query->open())
            ->where(fn (Builder $query) => $query->whereNull('end_requested_at')->orWhere('end_requested_at', '<=', $remindFrom))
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

        $deadline = $session->endDeadline();

        if ($deadline && now()->greaterThanOrEqualTo($deadline)) {
            $reason = match (true) {
                EnsureConfirmedByAnotherPersonAction::askerOf($session) === null => SessionEndReviewReasonEnum::askerGone,
                ! self::canProceed($session) => SessionEndReviewReasonEnum::cannotProceed,
                default => null,
            };

            if ($reason) {
                SendSessionEndToReviewAction::new()->execute($session, $reason);

                return;
            }

            $this->confirm($session);

            return;
        }

        $this->remind($session);
    }

    private function confirm(Session $session): void
    {
        $confirmed = SessionService::new()->confirmEndOnBehalfOfPlatform(
            $session,
            fn (Session $locked) => ($deadline = $locked->endDeadline()) !== null && now()->greaterThanOrEqualTo($deadline),
        );

        if ($confirmed) {
            Notification::send(self::everyone($confirmed), new SessionEndOutcomeNotification($confirmed, SessionEndOutcomeNotification::AUTO_CONFIRMED));
        }
    }

    // Once, to whoever has to confirm it (the other side of whoever asked).
    private function remind(Session $session): void
    {
        $reminded = SessionService::new()->withSessionLock($session, function (Session $locked) {
            if ($locked->status !== SessionStatusEnum::held_confirmation->value || ! $locked->end_requested_at || $locked->end_reminded_at) {
                return null;
            }

            $locked->update(['end_reminded_at' => now()]);

            return $locked;
        });

        if (! $reminded) {
            return;
        }

        $asker = EnsureConfirmedByAnotherPersonAction::askerOf($reminded);
        $recipients = $asker ? $reminded->otherParticipants($asker) : self::everyone($reminded);

        Notification::send($recipients, new SessionEndOutcomeNotification($reminded, SessionEndOutcomeNotification::REMINDER, $reminded->endDeadline()));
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
            Notification::send(self::everyone($started), new SessionEndOutcomeNotification($started, SessionEndOutcomeNotification::REMINDER, $started->endDeadline()));
        }
    }

    // Whether the therapy could go on, as EnsureTherapyCanProceedAction asks it of a person: an individual therapy's
    // counsellor isn't suspended and its client isn't a minor paused for a missing guardian; a group has an active
    // counsellor who isn't suspended and no current member (nor a client creator) paused. Read fresh.
    private static function canProceed(Session $session): bool
    {
        $for = $session->for;

        if ($for instanceof Therapy) {
            return ! $for->counsellor?->isSuspended()
                && ! ($for->addedby instanceof User && $for->addedby->isPausedForMissingGuardian(true));
        }

        if ($for instanceof GroupTherapy) {
            $counsellors = $for->activeCounsellors();

            return $counsellors->contains(fn (Counsellor $counsellor) => ! $counsellor->isSuspended())
                && ! $for->sessionParticipants()->contains(fn ($person) => $person instanceof User && ! $for->isCounsellorUser($person) && $person->isPausedForMissingGuardian(true));
        }

        return false;
    }

    /** @return Collection<int, User> */
    private static function everyone(Session $session): Collection
    {
        return collect($session->for ? $session->users : [])->filter(fn ($user) => $user instanceof User)->unique('id')->values();
    }
}
