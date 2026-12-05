<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Support\YourDataScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

// SCRUM-493 (TT-3.4f): the recordings lists. Facts only -- when, how long, when it goes, and what the person may do --
// never a name, who asked, who agreed or who withdrew, nor why one is set to be deleted (a complaint is never
// mentioned to a participant). Each in a fixed number of queries, however many recordings there are (review R4).
//
// - forTherapy(): the therapy page's list -- the recordings of an individual therapy's sessions this person may play
//   (EnsureUserCanPlaySessionRecordingAction's participant rule), so it is empty for anyone else, and never one set to
//   be deleted or kept after a deletion (D3). Each can be played or deleted.
// - forReport(): an administrator's report page -- the recordings the complaint-review unlock lets them play.
// - forPerson(): "What we hold about you" (and the suspended page) -- every recording the person was in that has
//   content (recording through available, not deleted; YourDataScope::sessionRecordings), deleted therapies' sessions
//   included, so a recording whose therapy page is gone can still be deleted. The user's decision D3: a recording set to
//   be deleted after a withdrawal (withdrawal_pending_at) is listed and counted only for the person whose withdrawal it
//   is (their own WITHDRAW answer in the session -- a withdrawal, a delete or an erasure); one kept after its therapy was
//   deleted only for the person who deleted the therapy (therapy_deleted_by, written when it was deleted; unknown for
//   older rows, and never set when an administrator deleted it -- then nobody sees it); one an administrator asked to
//   delete for nobody. Shown to that person as "set to be deleted", without a date.
class ListSessionRecordingsAction extends Action
{
    public const LIMIT = 50;

    public const STATE_AVAILABLE = 'available';

    public const STATE_PREPARING = 'preparing';

    public const STATE_SET_TO_DELETE = 'set_to_delete';

    private const WITH_CONTENT = [
        SessionRecordingStatusEnum::recording, SessionRecordingStatusEnum::stopping,
        SessionRecordingStatusEnum::processing, SessionRecordingStatusEnum::available,
    ];

    public function forTherapy(Therapy $therapy, ?User $user): array
    {
        if (! $user || $therapy->isHelpChat() || ! EnsureUserCanPlaySessionRecordingAction::participantMayPlayIn($user, $therapy)) {
            return [];
        }

        $recordings = SessionRecording::query()
            ->where('status', SessionRecordingStatusEnum::available->value)
            ->whereIn('session_id', Session::query()->where('for_type', Therapy::class)->where('for_id', $therapy->id)->select('id'))
            ->whereNotNull('path')
            ->whereNull('withdrawal_pending_at')
            ->whereNull('kept_after_therapy_deletion_at')
            ->whereNull('admin_delete_requested_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();

        if ($recordings->isEmpty()) {
            return [];
        }

        [$agreed, $withdrawnSessions] = $this->answers($recordings, $user);

        return $recordings
            ->filter(fn (SessionRecording $recording) => $agreed->has($recording->id) && ! $withdrawnSessions->has($recording->session_id)
                && EnsureUserCanPlaySessionRecordingAction::playable($recording))
            ->map(fn (SessionRecording $recording) => $this->item($recording, self::STATE_AVAILABLE, true))
            ->values()
            ->all();
    }

    // The administrator's report page: the recordings this report lets them play (the complaint-review unlock) -- empty
    // when the setting is off, the report is closed or names nobody, or the administrator is involved. The report and
    // administrator checks run once; "took part" once per session.
    public function forReport(Report $report, User $admin): array
    {
        $access = EnsureUserCanPlaySessionRecordingAction::new();
        $sessionIds = $access->reviewableSessionIds($admin, $report);

        if ($sessionIds->isEmpty()) {
            return [];
        }

        $recordings = SessionRecording::query()
            ->where('status', SessionRecordingStatusEnum::available->value)
            ->whereIn('session_id', $sessionIds->all())
            ->latest('id')
            ->limit(self::LIMIT)
            ->get()
            ->filter(fn (SessionRecording $recording) => EnsureUserCanPlaySessionRecordingAction::playable($recording));

        $tookPart = $recordings->pluck('session_id')->unique()
            ->mapWithKeys(fn (int $sessionId) => [$sessionId => EnsureUserCanPlaySessionRecordingAction::adminTookPart(
                $admin, $sessionId, EnsureUserCanPlaySessionRecordingAction::therapyOf($recordings->firstWhere('session_id', $sessionId)),
            )]);

        return $recordings
            ->reject(fn (SessionRecording $recording) => $tookPart[$recording->session_id])
            ->map(fn (SessionRecording $recording) => $this->item($recording, self::STATE_AVAILABLE, true))
            ->values()
            ->all();
    }

    // A fixed number of queries whatever the person holds (GetYourDataAction's rule): the count and the page of rows,
    // then -- only when there are some -- their sessions, therapies and this person's answers, each in one query.
    /** @return array{count: int, items: list<array>} */
    public function forPerson(User $user): array
    {
        $query = fn (): Builder => $this->visibleTo(YourDataScope::sessionRecordings($user), $user)
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(self::WITH_CONTENT))
            ->whereNull('deleted_at');

        $count = $query()->count();
        $recordings = $count > 0 ? $query()->latest('id')->limit(self::LIMIT)->get() : collect();

        if ($recordings->isEmpty()) {
            return ['count' => $count, 'items' => []];
        }

        $sessions = Session::withTrashed()->whereIn('id', $recordings->pluck('session_id')->unique())->get(['id', 'for_type', 'for_id'])->keyBy('id');
        $therapies = Therapy::withTrashed()
            ->whereIn('id', $sessions->where('for_type', Therapy::class)->pluck('for_id')->unique())
            ->with('counsellor:id,user_id')
            ->get(['id', 'addedby_type', 'addedby_id', 'counsellor_id', 'deleted_at'])
            ->keyBy('id');
        [$agreed, $withdrawnSessions] = $this->answers($recordings, $user);
        $mayPlayIn = $therapies->map(fn (Therapy $therapy) => EnsureUserCanPlaySessionRecordingAction::participantMayPlayIn($user, $therapy));

        return [
            'count' => $count,
            'items' => $recordings->map(function (SessionRecording $recording) use ($sessions, $agreed, $withdrawnSessions, $mayPlayIn) {
                $session = $sessions->get($recording->session_id);
                $canPlay = $session?->for_type === Therapy::class
                    && ($mayPlayIn[$session->for_id] ?? false)
                    && EnsureUserCanPlaySessionRecordingAction::playable($recording)
                    && EnsureUserCanPlaySessionRecordingAction::openToParticipants($recording)
                    && $agreed->has($recording->id)
                    && ! $withdrawnSessions->has($recording->session_id);

                // A withdrawal in the session dooms its recordings: shown as set to be deleted, not as still there,
                // while the queued delete runs (one held for a complaint is already hidden from all but its causer).
                $state = $withdrawnSessions->has($recording->session_id) ? self::STATE_SET_TO_DELETE : $this->stateOf($recording, $canPlay);

                return $this->item($recording, $state, $canPlay);
            })->all(),
        ];
    }

    // D3: a recording set to be deleted is visible only to the person who caused it (see the class comment).
    private function visibleTo(Builder $recordings, User $user): Builder
    {
        $ownWithdrawal = fn (QueryBuilder $consents) => $consents
            ->from('session_recording_consents')
            ->whereColumn('session_recording_consents.session_id', 'session_recordings.session_id')
            ->where('session_recording_consents.user_id', $user->id)
            ->where('session_recording_consents.decision', SessionRecordingConsentDecisionEnum::withdraw->value);

        return $recordings
            ->whereNull('admin_delete_requested_at')
            ->where(fn (Builder $q) => $q->whereNull('withdrawal_pending_at')->orWhereExists($ownWithdrawal))
            ->where(fn (Builder $q) => $q->whereNull('kept_after_therapy_deletion_at')->orWhere('therapy_deleted_by', $user->id));
    }

    // The recordings this person agreed to, and the sessions where anyone has withdrawn -- one query.
    /** @return array{0: Collection, 1: Collection} */
    private function answers(Collection $recordings, User $user): array
    {
        $rows = SessionRecordingConsent::query()
            ->whereIn('session_id', $recordings->pluck('session_id')->unique())
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('user_id', $user->id)->where('decision', SessionRecordingConsentDecisionEnum::agree->value))
                ->orWhere('decision', SessionRecordingConsentDecisionEnum::withdraw->value))
            ->get(['session_id', 'session_recording_id', 'user_id', 'decision']);

        return [
            $rows->where('decision', SessionRecordingConsentDecisionEnum::agree)->whereNotNull('session_recording_id')->pluck('session_recording_id')->flip(),
            $rows->where('decision', SessionRecordingConsentDecisionEnum::withdraw)->pluck('session_id')->flip(),
        ];
    }

    private function stateOf(SessionRecording $recording, bool $canPlay): string
    {
        if ($recording->withdrawal_pending_at || $recording->kept_after_therapy_deletion_at) {
            return self::STATE_SET_TO_DELETE;
        }

        return $canPlay || $recording->status === SessionRecordingStatusEnum::available ? self::STATE_AVAILABLE : self::STATE_PREPARING;
    }

    private function item(SessionRecording $recording, string $state, bool $canPlay): array
    {
        return [
            'id' => $recording->id,
            'sessionId' => $recording->session_id,
            'recordedAt' => $recording->created_at?->toIso8601String(),
            'durationSeconds' => $recording->duration_seconds,
            // Its due date -- not shown for one set to be deleted (it may go sooner or, held, later), nor once past.
            'deletesAt' => $state !== self::STATE_SET_TO_DELETE && $recording->expires_at?->isFuture() ? $recording->expires_at->toIso8601String() : null,
            'state' => $state,
            'canPlay' => $canPlay,
        ];
    }
}
