<?php

namespace Database\Seeders;

use App\Enums\MessageStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyTopic;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// SCRUM-613: "Chat Filter Demo Therapy" -- maria_garcia with Dr. Sarah Johnson (sarah_johnson), no session running -- for
// trying the chat's session picker and topic filter at /therapies/{id}/chat. Its sessions, newest first:
// - "Chat Filter Demo: Missed session" (failed, yesterday, no messages) -- newest, but the chat doesn't open on it;
// - "Chat Filter Demo: In-person session" (held, in person, 3 days ago, no messages);
// - "Chat Filter Demo: Second session" (held, online, 7 days ago, 6 messages, 3 about "Chat Filter Demo Topic: Sleep") --
//   the one the chat opens on;
// - "Chat Filter Demo: First session" (held, online, 14 days ago, 5 messages: 2 about Sleep, 1 about "Chat Filter Demo
//   Topic: Work").
// Picking "Chat Filter Demo Topic: Sleep" in the topic filter shows its 5 messages from both sessions. Made only if the
// therapy isn't there yet.
class ChatFilterDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const THERAPY = 'Chat Filter Demo Therapy';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        $client = User::query()->where('username', 'maria_garcia')->first();
        $counsellor = User::query()->where('username', 'sarah_johnson')->first()?->counsellor;
        throw_if(! $client || ! $counsellor, new RuntimeException('Chat filter demo seeder: expected maria_garcia and sarah_johnson (a counsellor) -- did createDemoUsers() run first?'));

        if (Therapy::query()->where('counsellor_id', $counsellor->id)->where('name', self::THERAPY)->exists()) {
            return;
        }

        DB::transaction(fn () => $this->seed($client, $counsellor));
    }

    private function seed(User $client, Counsellor $counsellor): void
    {
        $therapy = $client->addedTherapies()->create([
            'name' => self::THERAPY,
            'background_story' => 'Seeded therapy with past sessions, some messages about a topic, for trying the chat\'s session picker and topic filter (SCRUM-613).',
            'counsellor_id' => $counsellor->id,
            'session_type' => 'PERIODIC',
            'max_sessions' => 10,
            'payment_type' => 'FREE',
            'allow_in_person' => true,
            'anonymous' => false,
            'public' => false,
            'status' => TherapyStatusEnum::in_session->value,
        ]);

        $topic = fn (string $name) => $therapy->topics()->create([
            'name' => $name,
            'description' => 'Seeded topic for the chat\'s topic filter (SCRUM-613).',
            'counsellor_id' => $counsellor->id,
        ]);
        $sleep = $topic('Chat Filter Demo Topic: Sleep');
        $work = $topic('Chat Filter Demo Topic: Work');

        $first = $this->session($counsellor, $therapy, 'Chat Filter Demo: First session', 14, SessionTypeEnum::online, SessionStatusEnum::held);
        $this->messages($first, $client, $counsellor, [
            [$counsellor, 'Welcome. What would you like to focus on first?', null],
            [$client, 'Mostly my sleep. I wake up around 3am most nights.', $sleep],
            [$counsellor, 'Let\'s keep a short sleep diary this week: bedtime, wake time, and how rested you feel.', $sleep],
            [$client, 'Work has been busy too, which does not help.', $work],
            [$counsellor, 'Thank you for today. See you next week.', null],
        ]);

        $second = $this->session($counsellor, $therapy, 'Chat Filter Demo: Second session', 7, SessionTypeEnum::online, SessionStatusEnum::held);
        $this->messages($second, $client, $counsellor, [
            [$counsellor, 'Good to see you again. How did the week go?', null],
            [$client, 'I kept the sleep diary. Four nights I woke before 4am.', $sleep],
            [$counsellor, 'That is useful. Did anything differ on the nights you slept through?', $sleep],
            [$client, 'I stopped looking at my phone an hour before bed on those nights.', $sleep],
            [$counsellor, 'Let\'s try that every night this week and see what changes.', null],
            [$client, 'Okay, I will try.', null],
        ]);

        $this->session($counsellor, $therapy, 'Chat Filter Demo: In-person session', 3, SessionTypeEnum::in_person, SessionStatusEnum::held);
        $this->session($counsellor, $therapy, 'Chat Filter Demo: Missed session', 1, SessionTypeEnum::online, SessionStatusEnum::failed);

        // A topic set as current during a session is linked to it (SetCurrentTopicOfSessionAction) -- how the session list
        // names a message's topic.
        $first->topics()->attach([$sleep->id, $work->id]);
        $second->topics()->attach($sleep->id);
    }

    private function session(Counsellor $counsellor, Therapy $therapy, string $name, int $daysAgo, SessionTypeEnum $type, SessionStatusEnum $status): Session
    {
        $start = now()->subDays($daysAgo)->setTime(10, 0);

        $session = $counsellor->addedSessions()->make([
            'name' => $name,
            'about' => 'Seeded session for the chat\'s session picker (SCRUM-613).',
            'type' => $type->value,
            'status' => $status->value,
            'payment_type' => 'FREE',
            'start_time' => $start,
            'end_time' => $start->copy()->addHour(),
            'created_at' => $start->copy()->subDays(2),
        ]);
        $session->for()->associate($therapy);
        $session->save();

        return $session;
    }

    /** @param  array<int, array{0: User|Counsellor, 1: string, 2: ?TherapyTopic}>  $lines */
    private function messages(Session $session, User $client, Counsellor $counsellor, array $lines): void
    {
        foreach ($lines as $i => [$from, $content, $topic]) {
            $to = $from instanceof Counsellor ? $client : $counsellor;

            $from->sentMessages()->create([
                'content' => $content,
                'type' => 'NORMAL',
                'status' => MessageStatusEnum::sent->value,
                'confidential' => false,
                'therapy_topic_id' => $topic?->id,
                'to_id' => $to->id,
                'to_type' => $to::class,
                'for_id' => $session->id,
                'for_type' => Session::class,
                'created_at' => $session->start_time->copy()->addMinutes(2 + $i * 4),
                'updated_at' => $session->start_time->copy()->addMinutes(2 + $i * 4),
            ]);
        }
    }
}
