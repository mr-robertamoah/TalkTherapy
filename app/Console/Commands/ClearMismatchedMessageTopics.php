<?php

namespace App\Console\Commands;

use App\Models\Session;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// SCRUM-603: a one-off check for messages tagged with a topic that isn't their own therapy's -- written before the
// server checked it (EnsureMessageTopicBelongsToItsTherapyAction): a message not on a session (a case discussion's), or
// on a session of another therapy or group than the topic's. Deleted topics, sessions and messages are judged too (raw
// tables, no soft-delete scopes). By default it only reports (counts and message ids, never content); --clear then
// removes the topic from those messages, and nothing else (updated_at is left as it was, so no message reads as edited).
// Safe to re-run: a second run finds nothing.
class ClearMismatchedMessageTopics extends Command
{
    protected $signature = 'messages:clear-mismatched-topics
                            {--clear : Remove the topic from the messages found (otherwise only report them)}';

    protected $description = 'Find messages tagged with a topic that is not their own therapy\'s, and (--clear) remove that topic.';

    public function handle(): int
    {
        $ids = $this->mismatched()->orderBy('messages.id')->pluck('messages.id')->map(fn ($id) => (int) $id);

        if ($ids->isEmpty()) {
            $this->info('No message has a topic of another therapy.');

            return self::SUCCESS;
        }

        $this->line($ids->count().' message(s) have a topic that is not their own therapy\'s: '.$ids->implode(', '));

        if (! $this->option('clear')) {
            $this->line('Nothing changed. Run again with --clear to remove the topic from them.');

            return self::SUCCESS;
        }

        $cleared = 0;
        foreach ($ids->chunk(500) as $chunk) {
            // Re-checked in the update itself, so a row fixed meanwhile is left alone.
            $cleared += $this->mismatched()->whereIn('messages.id', $chunk->all())->update(['therapy_topic_id' => null]);
        }

        $this->info("Removed the topic from {$cleared} message(s).");

        return self::SUCCESS;
    }

    // Messages with a topic, unless they are on a session of the topic's own therapy or group.
    private function mismatched(): Builder
    {
        return DB::table('messages')
            ->whereNotNull('messages.therapy_topic_id')
            ->whereNotExists(fn (Builder $query) => $query
                ->selectRaw('1')
                ->from('sessions')
                ->join('therapy_topics', fn ($join) => $join
                    ->on('therapy_topics.topicable_type', '=', 'sessions.for_type')
                    ->on('therapy_topics.topicable_id', '=', 'sessions.for_id'))
                ->where('messages.for_type', Session::class)
                ->whereColumn('sessions.id', 'messages.for_id')
                ->whereColumn('therapy_topics.id', 'messages.therapy_topic_id'));
    }
}
