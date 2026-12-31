<?php

namespace App\Actions\Contact;

use App\Actions\Action;
use App\Enums\ContactStatusEnum;
use App\Models\Contact;
use App\Models\ContactEvent;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// SCRUM-584 (SCRUM-560 M6, the user's decision): a support message is kept for a year after an administrator marked it
// handled and last answered it (config support.message_retention_days), then deleted for good with its history and
// replies (contact_events).
// An open message is never deleted, however old -- someone is still waiting on it; reopening a handled one restarts
// its clock (handled_at is cleared, and set again when it is next handled). Daily, in batches.
// What stays: administrators' read records of it (admin_content_accesses, append-only -- they then name "a deleted
// support message") and any notices about it, which carry only its type and reference and follow their own retention
// (PruneNotificationsAction) -- as PruneHelpChatTranscriptsAction leaves them too.
class PruneContactMessagesAction extends Action
{
    private const BATCH = 200;

    // Deleting can't be undone, so a missing or mistyped setting must never shorten the year: anything under this is
    // refused and the run skipped, with an error logged.
    public const MINIMUM_DAYS = 30;

    // The configured period, or null when it isn't usable (the run is then skipped).
    public static function days(): ?int
    {
        $days = config('support.message_retention_days');

        return is_numeric($days) && (int) $days >= self::MINIMUM_DAYS ? (int) $days : null;
    }

    public function execute(): int
    {
        $days = self::days();
        if ($days === null) {
            Log::error('Support messages not pruned: CONTACT_MESSAGE_RETENTION_DAYS must be a number of at least '.self::MINIMUM_DAYS.' days.', ['configured' => config('support.message_retention_days')]);

            return 0;
        }

        $before = now()->subDays($days);
        $pruned = 0;

        self::due($before)
            ->select('id')
            ->chunkById(self::BATCH, function ($contacts) use (&$pruned, $before) {
                $pruned += DB::transaction(function () use ($contacts, $before) {
                    // Checked again inside the transaction: one reopened since the batch was read stays.
                    $ids = self::due($before)->whereKey($contacts->modelKeys())
                        ->lockForUpdate()
                        ->pluck('id');

                    // The events cascade with the message on MySQL; deleted here as well so it never rests on that.
                    ContactEvent::query()->whereIn('contact_id', $ids)->delete();

                    return Contact::query()->whereKey($ids)->delete();
                });
            });

        // A record of every permanent deletion run (never the messages' content or senders).
        Log::info('Support messages pruned.', ['pruned' => $pruned, 'handledBefore' => $before->toIso8601String()]);

        return $pruned;
    }

    // Handled before $before, and nothing has happened to it since -- a reply (or any step) after the cutoff restarts
    // the clock (review: a follow-up reply to a long-handled message mustn't vanish the next night).
    private static function due(CarbonInterface $before): Builder
    {
        return Contact::query()
            ->where('status', ContactStatusEnum::handled->value)
            ->whereNotNull('handled_at')
            ->where('handled_at', '<=', $before)
            ->whereDoesntHave('events', fn (Builder $events) => $events->where('created_at', '>', $before));
    }
}
