<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Actions\Report\ResolveReportUnlockScopeAction;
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

// SCRUM-493 (TT-3.4f): the recordings lists. Facts only -- when, how long, when it goes, and what the person may do --
// never a name, who asked, who agreed or who withdrew, nor why one is set to be deleted (a complaint is never
// mentioned to a participant).
//
// - forTherapy(): the therapy page's list -- the recordings of an individual therapy's sessions this person may play
//   (EnsureUserCanPlaySessionRecordingAction), so it is empty for anyone else. Each can be played or deleted.
// - forReport(): an administrator's report page -- the recordings the complaint-review unlock lets them play.
// - forPerson(): "What we hold about you" -- every recording the person was in that has content (recording through
//   available, not deleted; YourDataScope::sessionRecordings), deleted therapies' sessions included, so a recording
//   whose therapy page is gone can still be deleted. Playable ones say so; the rest are "being prepared" or "set to be
//   deleted" (withdrawn under a complaint, kept after the therapy was deleted, or an administrator's delete pending).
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
        if (! $user || $therapy->isHelpChat()) {
            return [];
        }

        $access = EnsureUserCanPlaySessionRecordingAction::new();

        return SessionRecording::query()
            ->where('status', SessionRecordingStatusEnum::available->value)
            ->whereIn('session_id', Session::query()->where('for_type', Therapy::class)->where('for_id', $therapy->id)->select('id'))
            ->latest('id')
            ->limit(self::LIMIT)
            ->get()
            ->filter(fn (SessionRecording $recording) => $access->allows($user, $recording))
            ->map(fn (SessionRecording $recording) => $this->item($recording, self::STATE_AVAILABLE, true))
            ->values()
            ->all();
    }

    // The administrator's report page: the recordings this report lets them play (the complaint-review unlock) -- empty
    // when the setting is off, the report is closed or names nobody, or the administrator is involved.
    public function forReport(Report $report, User $admin): array
    {
        if (! config('video.recording.admin_via_complaint_review')) {
            return [];
        }

        $sessionIds = ResolveReportUnlockScopeAction::new()->execute($report, withDeleted: true)->sessionIds;

        if ($sessionIds->isEmpty()) {
            return [];
        }

        $access = EnsureUserCanPlaySessionRecordingAction::new();

        return SessionRecording::query()
            ->where('status', SessionRecordingStatusEnum::available->value)
            ->whereIn('session_id', $sessionIds->all())
            ->latest('id')
            ->limit(self::LIMIT)
            ->get()
            ->filter(fn (SessionRecording $recording) => $access->allows($admin, $recording, $report))
            ->map(fn (SessionRecording $recording) => $this->item($recording, self::STATE_AVAILABLE, true))
            ->values()
            ->all();
    }

    // A fixed number of queries whatever the person holds (GetYourDataAction's rule): the count and the page of rows,
    // then -- only when there are some -- their sessions, therapies and this person's agreements, each in one query.
    /** @return array{count: int, items: list<array>} */
    public function forPerson(User $user): array
    {
        $query = fn (): Builder => YourDataScope::sessionRecordings($user)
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
        $agreed = SessionRecordingConsent::query()
            ->whereIn('session_recording_id', $recordings->pluck('id'))
            ->where('user_id', $user->id)
            ->where('decision', SessionRecordingConsentDecisionEnum::agree->value)
            ->pluck('session_recording_id')
            ->flip();

        return [
            'count' => $count,
            'items' => $recordings->map(function (SessionRecording $recording) use ($user, $sessions, $therapies, $agreed) {
                $session = $sessions->get($recording->session_id);
                $therapy = $session?->for_type === Therapy::class ? $therapies->get($session->for_id) : null;
                $canPlay = EnsureUserCanPlaySessionRecordingAction::playable($recording)
                    && EnsureUserCanPlaySessionRecordingAction::participantMayPlay($user, $recording, $therapy, $agreed->has($recording->id));

                return $this->item($recording, $this->stateOf($recording, $canPlay), $canPlay);
            })->all(),
        ];
    }

    private function stateOf(SessionRecording $recording, bool $canPlay): string
    {
        if ($recording->withdrawal_pending_at || $recording->kept_after_therapy_deletion_at || $recording->admin_delete_requested_at) {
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
