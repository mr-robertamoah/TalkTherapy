<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Enums\SessionEndReviewStatusEnum;
use App\Models\SessionEndReview;
use Illuminate\Support\Facades\Log;

// SCRUM-558 (M5): a closed session end review (decided, or superseded -- closed undecided) keeps a participant's words
// (its note) and who raised them for a year after it closed, its decided_at (config
// limits.session_end_review_note_retention_days), then those are cleared for good. The review itself stays -- the session's history, and the audit of who decided it, when and why (the PruneContactMessages
// pattern, minus deleting the row: a session's billing may rest on that decision). An open review is never touched.
// Daily, in batches.
class PruneSessionEndReviewNotesAction extends Action
{
    private const BATCH = 200;

    // Clearing can't be undone, so a missing or mistyped setting must never shorten the year.
    public const MINIMUM_DAYS = 30;

    public static function days(): ?int
    {
        $days = config('limits.session_end_review_note_retention_days');

        return is_numeric($days) && (int) $days >= self::MINIMUM_DAYS ? (int) $days : null;
    }

    public function execute(): int
    {
        $days = self::days();
        if ($days === null) {
            Log::error('Session end review notes not pruned: SESSION_END_REVIEW_NOTE_RETENTION_DAYS must be a number of at least '.self::MINIMUM_DAYS.' days.', ['configured' => config('limits.session_end_review_note_retention_days')]);

            return 0;
        }

        $before = now()->subDays($days);
        $pruned = 0;

        SessionEndReview::query()
            ->where('status', '!=', SessionEndReviewStatusEnum::open->value)
            ->where('decided_at', '<=', $before)
            ->where(fn ($q) => $q->whereNotNull('note')->orWhereNotNull('raised_by_id'))
            ->select('id')
            ->chunkById(self::BATCH, function ($reviews) use (&$pruned) {
                $pruned += SessionEndReview::query()->whereKey($reviews->modelKeys())
                    ->update(['note' => null, 'raised_by_type' => null, 'raised_by_id' => null]);
            });

        Log::info('Session end review notes pruned.', ['pruned' => $pruned, 'decidedBefore' => $before->toIso8601String()]);

        return $pruned;
    }
}
