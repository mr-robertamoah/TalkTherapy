<?php

use App\Models\Contact;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;

// SCRUM-580 (SCRUM-560 M2): sending a "Contact us" message (POST /support/messages, a web route for guests and
// signed-in people). Validated by CreateContactRequest; the sender is never taken from the form; what it is about is
// kept only for a participant; a honeypot answers bots without storing anything; 5 a minute and 20 a day per address.
// Helpers are file-local and sm2-prefixed (--parallel).

function sm2Post($test, array $data)
{
    return $test->postJson(route('support.messages.store'), $data);
}

function sm2Message(array $overrides = []): array
{
    return array_merge(['content' => 'A question about how sessions work.', 'type' => 'GENERAL'], $overrides);
}

function sm2Guest(array $overrides = []): array
{
    return sm2Message(array_merge(['name' => 'Ama Mensah', 'email' => 'ama@example.com'], $overrides));
}

test('a guest sends a message with a name and email, and gets its reference back', function () {
    $response = sm2Post($this, sm2Guest(['organisation' => 'Accra Youth Club']))->assertOk();

    $contact = Contact::sole();
    expect($contact->addedby_id)->toBeNull()
        ->and($contact->name)->toBe('Ama Mensah')
        ->and($contact->email)->toBe('ama@example.com')
        ->and($contact->organisation)->toBe('Accra Youth Club')
        ->and($contact->status->value)->toBe('open')
        ->and($contact->reference)->toBe('SUP-'.str_pad((string) $contact->id, 6, '0', STR_PAD_LEFT));

    $response->assertExactJson(['contact' => [
        'id' => $contact->id,
        'reference' => $contact->reference,
        'type' => 'GENERAL',
        'created_at' => $contact->created_at->toJSON(),
    ]]);
});

test('a signed-in person sends as their own account, whatever name, email or account the form names', function () {
    $user = User::factory()->adult()->create();
    $other = User::factory()->adult()->create();

    $this->actingAs($user);
    sm2Post($this, sm2Message(['name' => 'Someone Else', 'email' => 'else@example.com', 'addedbyType' => 'User', 'addedbyId' => $other->id]))->assertOk();

    $contact = Contact::sole();
    expect($contact->addedby_type)->toBe($user->getMorphClass())
        ->and($contact->addedby_id)->toBe($user->id)
        ->and($contact->name)->toBeNull()
        ->and($contact->email)->toBeNull();
});

test('a counsellor sends as their own account, never as a counsellor profile', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);

    $this->actingAs($counsellor->user);
    sm2Post($this, sm2Message(['addedbyType' => 'Counsellor', 'addedbyId' => $counsellor->id]))->assertOk();

    expect(Contact::sole()->addedby_type)->toBe($counsellor->user->getMorphClass())
        ->and(Contact::sole()->addedby_id)->toBe($counsellor->user->id);
});

test('the message is validated: type, length, and a guest\'s name and email', function (array $data, array $errors) {
    sm2Post($this, sm2Guest($data))->assertStatus(422)->assertJsonValidationErrors($errors);

    expect(Contact::count())->toBe(0);
})->with([
    'unknown type' => [['type' => 'COMPLAINT'], ['type']],
    'no type' => [['type' => null], ['type']],
    'too short' => [['content' => 'Too short'], ['content']],
    'too long' => [['content' => str_repeat('a', 5001)], ['content']],
    'no name' => [['name' => null], ['name']],
    'one-letter name' => [['name' => 'A'], ['name']],
    'long name' => [['name' => str_repeat('a', 101)], ['name']],
    'no email' => [['email' => null], ['email']],
    'bad email' => [['email' => 'not-an-email'], ['email']],
    'long email' => [['email' => str_repeat('a', 250).'@example.com'], ['email']],
    'long organisation' => [['organisation' => str_repeat('a', 151)], ['organisation']],
]);

test('a message of exactly 10 and 5000 characters is accepted', function () {
    sm2Post($this, sm2Guest(['content' => str_repeat('a', 10)]))->assertOk();
    sm2Post($this, sm2Guest(['content' => str_repeat('b', 5000)]))->assertOk();

    expect(Contact::count())->toBe(2);
});

test('a signed-in sender needs no name or email', function () {
    $this->actingAs(User::factory()->adult()->create());

    sm2Post($this, sm2Message())->assertOk();
});

test('the honeypot answers like a sent message and stores nothing', function () {
    $response = sm2Post($this, sm2Guest(['website' => 'http://spam.example']))->assertOk();

    expect(Contact::count())->toBe(0)
        ->and($response->json('contact.reference'))->toStartWith('SUP-')
        ->and(array_keys($response->json('contact')))->toBe(['id', 'reference', 'type', 'created_at']);
});

test('what a message is about is kept for a participant', function () {
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'public' => false]);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id]);
    $group->users()->attach($client->id, ['anonymous' => false]);

    $this->actingAs($client);
    sm2Post($this, sm2Message(['therapy' => $therapy->id]))->assertOk();
    sm2Post($this, sm2Message(['session' => $session->id, 'therapy' => $therapy->id]))->assertOk();
    sm2Post($this, sm2Message(['group' => $group->id]))->assertOk();

    $abouts = Contact::query()->orderBy('id')->get()->map(fn (Contact $contact) => [$contact->about_type, $contact->about_id])->all();
    expect($abouts)->toBe([
        [$therapy->getMorphClass(), $therapy->id],
        [$session->getMorphClass(), $session->id],
        [$group->getMorphClass(), $group->id],
    ]);
});

test('what a message is about is dropped, without an error, for someone not in it', function () {
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'public' => false]);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id]);

    $this->actingAs(User::factory()->adult()->create());
    sm2Post($this, sm2Message(['therapy' => $therapy->id, 'session' => $session->id, 'group' => $group->id]))->assertOk();
    sm2Post($this, sm2Message(['therapy' => 999999]))->assertOk();

    expect(Contact::query()->whereNotNull('about_type')->count())->toBe(0)
        ->and(Contact::count())->toBe(2);
});

test('an urgent help chat is never attached, even for its participant', function () {
    $client = User::factory()->adult()->create();
    $chat = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'public' => false, 'is_help_chat' => true]);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $chat->id]);

    $this->actingAs($client);
    sm2Post($this, sm2Message(['therapy' => $chat->id, 'session' => $session->id]))->assertOk();

    expect(Contact::sole()->about_type)->toBeNull();
});

test('a guest\'s message is never about anything', function () {
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id]);

    sm2Post($this, sm2Guest(['therapy' => $therapy->id]))->assertOk();

    expect(Contact::sole()->about_type)->toBeNull();
});

test('sending is limited to 5 a minute per address', function () {
    foreach (range(1, 5) as $i) {
        sm2Post($this, sm2Guest())->assertOk();
    }

    sm2Post($this, sm2Guest())->assertStatus(429);
    expect(Contact::count())->toBe(5);
});

test('sending is limited to 20 a day per address', function () {
    foreach (range(1, 4) as $minute) {
        foreach (range(1, 5) as $i) {
            sm2Post($this, sm2Guest())->assertOk();
        }
        $this->travel(2)->minutes();
    }

    sm2Post($this, sm2Guest())->assertStatus(429);
    expect(Contact::count())->toBe(20);

    $this->travel(1)->days();
    sm2Post($this, sm2Guest())->assertOk();
});

test('the old API route is gone', function () {
    expect(app('router')->getRoutes()->getByName('api.contacts.create'))->toBeNull();

    $this->postJson('/api/contacts', sm2Guest())->assertStatus(404);
    expect(Contact::count())->toBe(0);
});
