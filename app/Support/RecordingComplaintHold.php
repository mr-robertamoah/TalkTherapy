<?php

namespace App\Support;

use App\Enums\ReportStatusEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\Counsellor;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// SCRUM-491 (TT-3.4d, the user's decisions 2026-12-04): a session's recordings are held -- never deleted by expiry,
// retention, a therapy's deletion or a counsellor's withdrawal -- while there is an open complaint about that
// session. The client's own withdrawal and an administrator's explicit "delete this therapy's recordings now" still
// delete at once.
//
// "An open complaint" is a report (reports table) whose status is open or under_review (ReportStatusEnum::isActive(),
// the same states that unlock confidential messages) and whose subject is that session, or the individual therapy
// it belongs to. Unlike ResolveReportUnlockScopeAction it does not require the report to name a reported person, and it
// resolves the subject with deleted sessions and therapies included (the case it exists for); reports about a person,
// a post or a discussion don't hold anything. Once every such report is resolved or dismissed, normal expiry applies.
//
// A cap (security review M3): a hold keeps a recording at most video.recording.complaint_hold_max_days past the
// moment it was due to go -- its expires_at, or the withdrawal that was deferred (withdrawal_pending_at), whichever is
// earlier -- then it is deleted even with the complaint still open. A recording with neither has no such moment yet,
// so nothing to cap.
//
// The one definition. Session level: isHeld() / scope() -- "is there an open complaint". Recording level, with the
// cap: holds() / scopeHolding() -- "may this recording not be deleted yet". The retention sweep (TT-3.4f, SCRUM-493)
// must use the recording-level forms.
final class RecordingComplaintHold
{
    public static function isHeld(Session|int $session): bool
    {
        return self::openReportIdsFor($session) !== [];
    }

    // The open reports holding a session (ids only -- for logs).
    /** @return list<int> */
    public static function openReportIdsFor(Session|int $session): array
    {
        $sessionId = $session instanceof Session ? $session->id : $session;
        $session = Session::withTrashed()->find($sessionId, ['id', 'for_type', 'for_id']);

        if (! $session) {
            return [];
        }

        return DB::table('reports')
            ->whereIn('status', self::openStatuses())
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('reportable_type', Session::class)->where('reportable_id', $session->id))
                ->when($session->for_type === Therapy::class, fn ($query) => $query
                    ->orWhere(fn ($query) => $query->where('reportable_type', Therapy::class)->where('reportable_id', $session->for_id))))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    // SCRUM-493 (the user's decision D4): whether $user is the person one of these open reports names -- as a User, or as
    // a Counsellor whose user they are (Report::reportedParty(), the one answer to "who is this report about").
    /** @param  list<int>  $reportIds */
    public static function isReportedPerson(array $reportIds, User $user): bool
    {
        return Report::query()->whereIn('id', $reportIds)->get()->contains(function (Report $report) use ($user) {
            $party = $report->reportedParty();

            if ($party instanceof Counsellor) {
                return (int) $party->user_id === (int) $user->id;
            }

            return $party instanceof User && (int) $party->id === (int) $user->id;
        });
    }

    // Whether this recording may not be deleted yet: its session is held and the cap hasn't been reached.
    public static function holds(SessionRecording $recording): bool
    {
        return ! self::capReached($recording) && self::isHeld($recording->session_id);
    }

    // Held by an open complaint, but kept as long as the cap allows (so it goes despite the complaint).
    public static function capReached(SessionRecording $recording): bool
    {
        $dueAt = collect([$recording->expires_at, $recording->withdrawal_pending_at])->filter()->min();

        return $dueAt !== null && Carbon::parse($dueAt)->lte(self::capCutoff());
    }

    // Session level: restricts a session_recordings query to recordings whose session has an open complaint ($held
    // true), or hasn't ($held false).
    public static function scope(Builder $recordings, bool $held = true): Builder
    {
        return $held ? $recordings->whereExists(self::openReportsFor(...)) : $recordings->whereNotExists(self::openReportsFor(...));
    }

    // Recording level, with the cap: recordings that may not be deleted yet ($holding true), or may ($holding false).
    public static function scopeHolding(Builder $recordings, bool $holding = true): Builder
    {
        $cutoff = self::capCutoff();
        $withinCap = fn ($query) => $query
            ->where(fn ($query) => $query->whereNull('session_recordings.expires_at')->orWhere('session_recordings.expires_at', '>', $cutoff))
            ->where(fn ($query) => $query->whereNull('session_recordings.withdrawal_pending_at')->orWhere('session_recordings.withdrawal_pending_at', '>', $cutoff));

        return $holding
            ? $recordings->where(fn ($query) => $withinCap($query)->whereExists(self::openReportsFor(...)))
            : $recordings->where(fn ($query) => $query
                ->whereNotExists(self::openReportsFor(...))
                ->orWhere(fn ($query) => $query
                    ->where('session_recordings.expires_at', '<=', $cutoff)
                    ->orWhere('session_recordings.withdrawal_pending_at', '<=', $cutoff)));
    }

    // For the administrator's report page (security review M3): how many recordings with content (not deleted, not a
    // request that never recorded) this report is holding now -- 0 once it is closed.
    public static function recordingsHeldBy(Report $report): int
    {
        if (! $report->isActive()) {
            return 0;
        }

        $sessionIds = match ($report->reportable_type) {
            Session::class => [(int) $report->reportable_id],
            Therapy::class => Session::withTrashed()->where('for_type', Therapy::class)->where('for_id', $report->reportable_id)->pluck('id')->all(),
            default => [],
        };

        if ($sessionIds === []) {
            return 0;
        }

        return self::scopeHolding(SessionRecording::query()
            ->whereIn('session_id', $sessionIds)
            ->whereNotIn('status', SessionRecordingStatusEnum::valuesOf([
                SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::not_recorded,
                SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::consenting,
            ])))
            ->count();
    }

    private static function capCutoff(): Carbon
    {
        return now()->subDays((int) config('video.recording.complaint_hold_max_days'));
    }

    private static function openReportsFor(QueryBuilder $query): void
    {
        $query->from('reports')
            ->whereIn('reports.status', self::openStatuses())
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query
                    ->where('reports.reportable_type', Session::class)
                    ->whereColumn('reports.reportable_id', 'session_recordings.session_id'))
                ->orWhere(fn ($query) => $query
                    ->where('reports.reportable_type', Therapy::class)
                    ->whereExists(fn ($sessions) => $sessions
                        ->from('sessions')
                        ->whereColumn('sessions.id', 'session_recordings.session_id')
                        ->where('sessions.for_type', Therapy::class)
                        ->whereColumn('sessions.for_id', 'reports.reportable_id'))));
    }

    /** @return list<string> */
    private static function openStatuses(): array
    {
        return array_values(array_map(fn (ReportStatusEnum $status) => $status->value, array_filter(ReportStatusEnum::cases(), fn (ReportStatusEnum $status) => $status->isActive())));
    }
}
