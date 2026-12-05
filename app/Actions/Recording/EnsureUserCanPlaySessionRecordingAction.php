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
use Illuminate\Support\Collection;
use Throwable;

// SCRUM-493 (TT-3.4f): who may play a session recording -- run when a play link is made AND on every request to the
// stream (each Range request too): a signed link is never authorisation by itself (the SCRUM-489 rule). Every refusal
// is the same 404 (SessionRecordingUnavailableException), so nothing about a recording or a complaint can be learned
// from it.
//
// For anyone (playable()): an `available` recording with a file, not deleted, and no administrator's delete pending.
//
// A participant ($report null), in three parts so the lists can answer them in a fixed number of queries
// (ListSessionRecordingsAction):
// - openToParticipants(): not set to be deleted after a withdrawal (withdrawal_pending_at), not kept after its therapy
//   was deleted, and not past its due date even while a complaint holds it (review M1);
// - participantMayPlayIn(): recording switched on (SessionRecordingFeature::isOn() -- decision-log SCRUM-493), the 1:1
//   therapy not deleted, the person its client or its current counsellor, that role listed in video.recording.viewers,
//   and a counsellor's counsellor role not suspended (review M4);
// - they agreed to THIS recording (so a counsellor assigned later can't listen to a session they weren't in), and nobody
//   has withdrawn in the session (review R3: once anyone withdraws, nobody listens again).
//
// An administrator ($report given): only with video.recording.admin_via_complaint_review on, through that report --
// still open or under review, naming the reported person (ResolveReportUnlockScopeAction, the confidential-message
// rule, with deleted sessions and therapies included), about this recording's session or its therapy -- and only an
// administrator who took no part: not involved in the report or the therapy, no consent answer in the session and not
// the one who asked to record it (review L1). The complaint-review exception (the user's decisions): a recording kept
// after its therapy was deleted, one whose deletion a complaint deferred (withdrawal_pending_at, D1), one past its due
// date or in a session with a withdrawal are all playable this way. Not gated on isOn(): a complaint review needs the
// evidence whatever the toggle says. The caller logs each play (RecordAdminContentReadAction).
class EnsureUserCanPlaySessionRecordingAction extends Action
{
    public function execute(?User $user, ?SessionRecording $recording, ?Report $report = null): void
    {
        if (! $user || ! $recording || ! self::playable($recording)) {
            throw new SessionRecordingUnavailableException;
        }

        $therapy = self::therapyOf($recording);

        $allowed = $report
            ? $this->adminMayPlay($user, $recording, $therapy, $report)
            : self::openToParticipants($recording)
                && self::participantMayPlayIn($user, $therapy)
                && SessionRecordingConsent::query()
                    ->where('session_recording_id', $recording->id)
                    ->where('user_id', $user->id)
                    ->where('decision', SessionRecordingConsentDecisionEnum::agree->value)
                    ->exists()
                && ! SessionRecordingConsent::sessionHasWithdrawal($recording->session_id);

        if (! $allowed) {
            throw new SessionRecordingUnavailableException;
        }
    }

    // The same answer as execute(), without throwing.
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
        if (WithdrawSessionRecordingConsentAction::isClientOf($therapy, $user)) {
            return 'client';
        }

        return $therapy?->counsellor?->user_id && (int) $therapy->counsellor->user_id === (int) $user->id ? 'counsellor' : null;
    }

    public static function playable(SessionRecording $recording): bool
    {
        return $recording->status === SessionRecordingStatusEnum::available
            && $recording->disk && $recording->path && ! $recording->deleted_at
            && ! $recording->admin_delete_requested_at;
    }

    public static function openToParticipants(SessionRecording $recording): bool
    {
        return ! $recording->withdrawal_pending_at
            && ! $recording->kept_after_therapy_deletion_at
            && ! ($recording->expires_at && $recording->expires_at->lte(now()));
    }

    // The per-person part of the participant rule -- the same for every recording of one therapy.
    public static function participantMayPlayIn(User $user, ?Therapy $therapy): bool
    {
        if (! $therapy || $therapy->trashed() || ! SessionRecordingFeature::isOn()) {
            return false;
        }

        $role = self::roleOf($user, $therapy);

        if ($role === null || ! in_array($role, (array) config('video.recording.viewers'), true)) {
            return false;
        }

        return $role !== 'counsellor' || ! $user->isSuspendedAsCounsellor();
    }

    // The sessions a report lets this administrator review recordings of (empty when it lets them review none) -- the
    // part of the administrator rule that is the same for every recording of the report.
    public function reviewableSessionIds(User $admin, Report $report): Collection
    {
        if (! $admin->isAdmin() || ! config('video.recording.admin_via_complaint_review')) {
            return collect();
        }

        try {
            EnsureAdminCanReviewReportAction::new()->execute($admin, $report);
        } catch (Throwable) {
            return collect();
        }

        return ResolveReportUnlockScopeAction::new()->execute($report, withDeleted: true)->sessionIds;
    }

    // Review L1: an administrator who took part -- involved in the therapy in oversight (Report::involves() can't see a
    // deleted therapy, so the therapy is asked directly), with a consent answer in the session, or the one who asked to
    // record it -- can't use the complaint review for it.
    public static function adminTookPart(User $admin, int $sessionId, ?Therapy $therapy): bool
    {
        return ! $therapy
            || $therapy->involvesInOversight($admin)
            || SessionRecordingConsent::query()->where('session_id', $sessionId)->where('user_id', $admin->id)->exists()
            || SessionRecording::query()->where('session_id', $sessionId)->where('requested_by_user_id', $admin->id)->exists();
    }

    public static function therapyOf(SessionRecording $recording): ?Therapy
    {
        $session = Session::withTrashed()->find($recording->session_id, ['id', 'for_type', 'for_id']);

        return $session?->for_type === Therapy::class ? Therapy::withTrashed()->find($session->for_id) : null;
    }

    private function adminMayPlay(User $user, SessionRecording $recording, ?Therapy $therapy, Report $report): bool
    {
        return $this->reviewableSessionIds($user, $report)->contains($recording->session_id)
            && ! self::adminTookPart($user, $recording->session_id, $therapy);
    }
}
