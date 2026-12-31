<?php

use App\Actions\Message\EnsureMessageTopicBelongsToItsTherapyAction;
use App\DTOs\CreateMessageDTO;
use App\Enums\SessionStatusEnum;
use App\Exceptions\MessageException;
use App\Models\Counsellor;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Message;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyTopic;
use App\Models\User;

// SCRUM-603: a message's topic must be one of its own therapy's (or group's) topics -- checked on create and on update
// (422 otherwise), and `messages:clear-mismatched-topics` reports, then (--clear) clears, the rows written before.

// [client, counsellor, therapy, session] -- a 1:1 therapy with a session messages can be sent in.
function mtoTherapy(): array
{
    $client = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id]);
    $session = Session::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::in_session_confirmation->value,
        'for_type' => Therapy::class, 'for_id' => $therapy->id,
    ]);

    return [$client, $counsellor, $therapy, $session];
}

function mtoTopic(Therapy|GroupTherapy $for, Counsellor $counsellor, string $name = 'mto topic'): TherapyTopic
{
    return $for->topics()->create(['name' => $name, 'description' => 'x', 'counsellor_id' => $counsellor->id]);
}

function mtoSend($test, User $client, Counsellor $counsellor, Session $session, array $extra = [])
{
    return $test->actingAs($client)->postJson(route('api.messages.create'), [
        'content' => 'mto hello', 'type' => 'NORMAL',
        'fromId' => $client->id, 'fromType' => 'User',
        'toId' => $counsellor->id, 'toType' => 'Counsellor',
        'forId' => $session->id, 'forType' => 'Session',
        ...$extra,
    ]);
}

test('a message on a session can be tagged with its own therapy\'s topic', function () {
    [$client, $counsellor, $therapy, $session] = mtoTherapy();
    $topic = mtoTopic($therapy, $counsellor);

    mtoSend($this, $client, $counsellor, $session, ['topicId' => $topic->id])->assertOk();

    expect(Message::latest('id')->first()->therapy_topic_id)->toBe($topic->id);
});

test('another therapy\'s topic is refused on create with a 422, and nothing is stored', function () {
    [$client, $counsellor, , $session] = mtoTherapy();
    [, $otherCounsellor, $otherTherapy] = mtoTherapy();
    $foreign = mtoTopic($otherTherapy, $otherCounsellor);

    mtoSend($this, $client, $counsellor, $session, ['topicId' => $foreign->id])
        ->assertStatus(422)
        ->assertJsonPath('message', EnsureMessageTopicBelongsToItsTherapyAction::MESSAGE);

    expect(Message::query()->where('content', 'mto hello')->exists())->toBeFalse();
});

test('a group\'s topic is refused on a 1:1 therapy\'s session even when the ids match', function () {
    [$client, $counsellor, $therapy, $session] = mtoTherapy();
    // A group's topic whose group id happens to equal the 1:1 therapy's id.
    $topic = mtoTopic($therapy, $counsellor);
    $topic->forceFill(['topicable_type' => GroupTherapy::class])->save();

    mtoSend($this, $client, $counsellor, $session, ['topicId' => $topic->id])->assertStatus(422);
});

test('editing a message to another therapy\'s topic is refused; its own topic is accepted', function () {
    [$client, $counsellor, $therapy, $session] = mtoTherapy();
    [, $otherCounsellor, $otherTherapy] = mtoTherapy();
    $own = mtoTopic($therapy, $counsellor);
    $foreign = mtoTopic($otherTherapy, $otherCounsellor);

    $id = mtoSend($this, $client, $counsellor, $session)->assertOk()->json('message.id');

    $this->actingAs($client)->postJson(route('api.messages.update', ['messageId' => $id]), ['content' => 'mto edited', 'topicId' => $foreign->id])
        ->assertStatus(422)
        ->assertJsonPath('message', EnsureMessageTopicBelongsToItsTherapyAction::MESSAGE);
    expect(Message::find($id)->therapy_topic_id)->toBeNull();

    $this->actingAs($client)->postJson(route('api.messages.update', ['messageId' => $id]), ['content' => 'mto edited', 'topicId' => $own->id])->assertOk();
    expect(Message::find($id)->therapy_topic_id)->toBe($own->id);
});

test('a message not on a session (a case discussion\'s) can have no topic at all', function () {
    [, $counsellor, $therapy] = mtoTherapy();
    $topic = mtoTopic($therapy, $counsellor);
    $discussion = Discussion::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]);

    $dto = CreateMessageDTO::new()->fromArray(['for' => $discussion, 'therapyTopic' => $topic]);

    expect(fn () => EnsureMessageTopicBelongsToItsTherapyAction::new()->execute($dto))
        ->toThrow(MessageException::class, EnsureMessageTopicBelongsToItsTherapyAction::MESSAGE);
});

test('the one-off check reports mismatched topics, changes nothing without --clear, and clears only those with it', function () {
    [$client, $counsellor, $therapy, $session] = mtoTherapy();
    [, $otherCounsellor, $otherTherapy] = mtoTherapy();
    $own = mtoTopic($therapy, $counsellor);
    $foreign = mtoTopic($otherTherapy, $otherCounsellor);
    $discussion = Discussion::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]);

    $make = function (mixed $for, ?TherapyTopic $topic) use ($client): Message {
        $message = Message::factory()->create(['from_type' => User::class, 'from_id' => $client->id, 'therapy_topic_id' => $topic?->id]);
        $message->for()->associate($for)->save();

        return $message;
    };
    $good = $make($session, $own);
    $wrongTherapy = $make($session, $foreign);
    $onDiscussion = $make($discussion, $own);
    $none = $make($session, null);
    $updatedAt = $wrongTherapy->fresh()->updated_at;

    $this->artisan('messages:clear-mismatched-topics')
        ->expectsOutputToContain("2 message(s) have a topic that is not their own therapy's (message id:topic id): {$wrongTherapy->id}:{$foreign->id}, {$onDiscussion->id}:{$own->id}")
        ->assertSuccessful();
    expect($wrongTherapy->fresh()->therapy_topic_id)->toBe($foreign->id);

    $this->artisan('messages:clear-mismatched-topics --clear')->expectsOutputToContain('Removed the topic from 2 message(s).')->assertSuccessful();

    expect($wrongTherapy->fresh()->therapy_topic_id)->toBeNull()
        ->and($onDiscussion->fresh()->therapy_topic_id)->toBeNull()
        ->and($good->fresh()->therapy_topic_id)->toBe($own->id)
        ->and($none->fresh()->therapy_topic_id)->toBeNull()
        ->and($wrongTherapy->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();

    $this->artisan('messages:clear-mismatched-topics')->expectsOutputToContain('No message has a topic of another therapy.')->assertSuccessful();
});
