<?php

namespace App\Support;

use App\Enums\ReportStatusEnum;
use App\Models\Session;
use App\Models\Therapy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

// SCRUM-491 (TT-3.4d, the user's decision 2026-12-04): a session's recordings are held -- never deleted by expiry,
// retention or a therapy's deletion -- while there is an open complaint about that session. Withdrawal (the client's
// or counsellor's right) and an administrator's explicit "delete this therapy's recordings now" still delete at once.
//
// "An open complaint" is a report (reports table) whose status is open or under_review (ReportStatusEnum::isActive(),
// the same states that unlock confidential messages) and whose subject is that session, or the individual therapy
// it belongs to. Unlike ResolveReportUnlockScopeAction it does not require the report to name a reported person, and it
// resolves the subject with deleted sessions and therapies included (the case it exists for); reports about a person,
// a post or a discussion don't hold anything. Once every such report is resolved or dismissed, normal expiry applies.
//
// The one definition: isHeld() for one session, scopeHeld() for a query on session_recordings. The retention sweep
// (TT-3.4f, SCRUM-493) must use it.
final class RecordingComplaintHold
{
    public static function isHeld(Session|int $session): bool
    {
        $sessionId = $session instanceof Session ? $session->id : $session;
        $session = Session::withTrashed()->find($sessionId, ['id', 'for_type', 'for_id']);

        if (! $session) {
            return false;
        }

        return self::openReports()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('reportable_type', Session::class)->where('reportable_id', $session->id))
                ->when($session->for_type === Therapy::class, fn ($query) => $query
                    ->orWhere(fn ($query) => $query->where('reportable_type', Therapy::class)->where('reportable_id', $session->for_id))))
            ->exists();
    }

    // Restricts a session_recordings query to recordings that are held ($held true) or not held ($held false).
    public static function scope(Builder $recordings, bool $held = true): Builder
    {
        $reports = fn (QueryBuilder $query) => $query
            ->from('reports')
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

        return $held ? $recordings->whereExists($reports) : $recordings->whereNotExists($reports);
    }

    /** @return list<string> */
    private static function openStatuses(): array
    {
        return array_values(array_map(fn (ReportStatusEnum $status) => $status->value, array_filter(ReportStatusEnum::cases(), fn (ReportStatusEnum $status) => $status->isActive())));
    }

    private static function openReports()
    {
        return DB::table('reports')->whereIn('status', self::openStatuses());
    }
}
