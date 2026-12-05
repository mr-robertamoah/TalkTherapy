<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Actions\Report\EnsureAdminCanReviewReportAction;
use App\Actions\Report\ResolveReportUnlockScopeAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\SessionRecordingUnavailableException;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Support\SessionRecordingFeature;
use Closure;
use Throwable;

// SCRUM-493 (TT-3.4f): who may play a session recording -- run when a play link is made AND on every request to the
// stream (each Range request too): a signed link is never authorisation by itself (the SCRUM-489 rule). Every refusal
// is the same 404 (SessionRecordingUnavailableException), so nothing about a recording or a complaint can be learned
// from it.
//
// Only an `available` recording with a file is playable, and never one set to be deleted or kept for a review
// (withdrawal_pending_at, admin_delete_requested_at, kept_after_therapy_deletion_at -- the SCRUM-491 rule: the person
// who withdrew must not keep listening to it).
//
// A participant ($report null): recording switched on (SessionRecordingFeature::isOn() -- decision-log SCRUM-493), their
// role listed in video.recording.viewers, and both: they are the 1:1 therapy's client or its current counsellor, and
// they agreed to THIS recording (so a counsellor assigned later can't listen to a session they weren't in). A deleted
// therapy's recording is never playable by its participants.
//
// An administrator ($report given): only with video.recording.admin_via_complaint_review on, through that report --
// still open or under review, naming the reported person (ResolveReportUnlockScopeAction, the confidential-message
// rule, with deleted sessions and therapies included), about this recording's session or its therapy -- and only an
// administrator the report and the therapy don't involve. A recording kept after its therapy was deleted is playable
// this way and no other. Not gated on isOn(): a complaint review needs the evidence whatever the toggle says. The
// caller logs each play (RecordAdminContentReadAction).
class EnsureUserCanPlaySessionRecordingAction extends Action
{
    public function execute(?User $user, ?SessionRecording $recording, ?Report $report = null): void
    {
        if (! $user || ! $recording || ! self::playable($recording)) {
            throw new SessionRecordingUnavailableException;
        }

        $therapy = $this->therapyOf($recording);

        $allowed = $report
            ? $this->adminMayPlay($user, $recording, $therapy, $report)
            : self::participantMayPlay($user, $recording, $therapy, fn () => SessionRecordingConsent::query()
                ->where('session_recording_id', $recording->id)
                ->where('user_id', $user->id)
                ->where('decision', SessionRecordingConsentDecisionEnum::agree->value)
                ->exists());

        if (! $allowed) {
            throw new SessionRecordingUnavailableException;
        }
    }

    // The same answer as execute(), without throwing -- for lists that show a Play button.
    public function allows(User $user, SessionRecording $recording, ?Report $report = null): bool
    {
        try {
            $this->execute($user, $recording, $report);

            return true;
        } catch (SessionRecordingUnavailableException) {
            return false;
        }
    }

    // The person's role in the recording's therapy -- 'client', 'counsellor' or null. The therapy as it is now (deleted
    // ones included, for the callers that list a deleted therapy's recordings).
    public static function roleOf(User $user, ?Therapy $therapy): ?string
    {
        if (! $therapy) {
            return null;
        }

        if ($therapy->addedby_type === User::class && (int) $therapy->addedby_id === (int) $user->id) {
            return 'client';
        }

        return $therapy->counsellor?->user_id && (int) $therapy->counsellor->user_id === (int) $user->id ? 'counsellor' : null;
    }

    public static function playable(SessionRecording $recording): bool
    {
        return $recording->status === SessionRecordingStatusEnum::available
            && $recording->disk && $recording->path && ! $recording->deleted_at
            && ! $recording->withdrawal_pending_at && ! $recording->admin_delete_requested_at;
    }

    // The participant rule, for a recording already known to be playable(), with its therapy (deleted ones included) and
    // whether this person agreed to it given -- so a list can answer it for many recordings in a fixed number of
    // queries (ListSessionRecordingsAction). $agreed is only asked when everything else allows it.
    public static function participantMayPlay(User $user, SessionRecording $recording, ?Therapy $therapy, bool|Closure $agreed): bool
    {
        if ($recording->kept_after_therapy_deletion_at || ! $therapy || $therapy->trashed() || ! SessionRecordingFeature::isOn()) {
            return false;
        }

        $role = self::roleOf($user, $therapy);

        return $role !== null
            && in_array($role, (array) config('video.recording.viewers'), true)
            && ($agreed instanceof Closure ? $agreed() : $agreed);
    }

    private function adminMayPlay(User $user, SessionRecording $recording, ?Therapy $therapy, Report $report): bool
    {
        if (! $user->isAdmin() || ! config('video.recording.admin_via_complaint_review') || ! $therapy) {
            return false;
        }

        try {
            EnsureAdminCanReviewReportAction::new()->execute($user, $report);
        } catch (Throwable) {
            return false;
        }

        // Report::involves() can't see a deleted therapy (its reportable isn't loaded), so the therapy is asked directly.
        if ($therapy->involvesInOversight($user)) {
            return false;
        }

        return ResolveReportUnlockScopeAction::new()->execute($report, withDeleted: true)->sessionIds->contains($recording->session_id);
    }

    private function therapyOf(SessionRecording $recording): ?Therapy
    {
        $session = Session::withTrashed()->find($recording->session_id, ['id', 'for_type', 'for_id']);

        return $session?->for_type === Therapy::class ? Therapy::withTrashed()->find($session->for_id) : null;
    }
}
