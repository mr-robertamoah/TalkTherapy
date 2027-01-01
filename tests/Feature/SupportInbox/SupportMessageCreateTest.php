<?php

use App\Enums\SuspensionScopeEnum;
use App\Models\Contact;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Support\ClientAddress;
use Illuminate\Support\Facades\Log;

// SCRUM-580 (SCRUM-560 M2): sending a "Contact us" message (POST /support/messages, a web route for guests and
// signed-in people). Validated by CreateContactRequest; the sender is never taken from the form; what it is about is
// kept only for a participant; a honeypot answers bots without storing anything; 5 a minute and 20 a day per address.
// Helpers are file-local and smc-prefixed (--parallel).

function smcPost($test, array $data)
{
    return $test->postJson(route('support.messages.store'), $data);
}

function smcMessage(array $overrides = []): array
{
    return array_merge(['content' => 'A question about how sessions work.', 'type' => 'GENERAL'], $overrides);
}

function smcGuest(array $overrides = []): array
{
    return smcMessage(array_merge(['name' => 'Ama Mensah', 'email' => 'ama@example.com'], $overrides));
}

test('a guest sends a message with a name and email, and gets its reference back', function () {
    $response = smcPost($this, smcGuest(['organisation' => 'Accra Youth Club']))->assertOk();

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
    smcPost($this, smcMessage(['name' => 'Someone Else', 'email' => 'else@example.com', 'addedbyType' => 'User', 'addedbyId' => $other->id]))->assertOk();

    $contact = Contact::sole();
    expect($contact->addedby_type)->toBe($user->getMorphClass())
        ->and($contact->addedby_id)->toBe($user->id)
        ->and($contact->name)->toBeNull()
        ->and($contact->email)->toBeNull();
});

test('a counsellor sends as their own account, never as a counsellor profile', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);

    $this->actingAs($counsellor->user);
    smcPost($this, smcMessage(['addedbyType' => 'Counsellor', 'addedbyId' => $counsellor->id]))->assertOk();

    expect(Contact::sole()->addedby_type)->toBe($counsellor->user->getMorphClass())
        ->and(Contact::sole()->addedby_id)->toBe($counsellor->user->id);
});

test('the message is validated: type, length, and a guest\'s name and email', function (array $data, array $errors) {
    smcPost($this, smcGuest($data))->assertStatus(422)->assertJsonValidationErrors($errors);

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
    smcPost($this, smcGuest(['content' => str_repeat('a', 10)]))->assertOk();
    smcPost($this, smcGuest(['content' => str_repeat('b', 5000)]))->assertOk();

    expect(Contact::count())->toBe(2);
});

test('a signed-in sender needs no name or email', function () {
    $this->actingAs(User::factory()->adult()->create());

    smcPost($this, smcMessage())->assertOk();
});

test('the honeypot answers like a sent message, stores nothing, and logs the hit without the words', function () {
    Log::spy();
    $real = Contact::factory()->create();

    $first = smcPost($this, smcGuest(['website' => 'http://spam.example', 'content' => 'Buy cheap things here now.']))->assertOk();
    $second = smcPost($this, smcGuest(['website' => 'http://spam.example']))->assertOk();

    expect(Contact::count())->toBe(1)
        ->and($first->json('contact.reference'))->toStartWith('SUP-')
        ->and(array_keys($first->json('contact')))->toBe(['id', 'reference', 'type', 'created_at'])
        ->and($first->json('contact.id'))->toBeGreaterThan($real->id)
        ->and($second->json('contact.id'))->toBeGreaterThan($first->json('contact.id'));

    Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'honeypot')
        && $context['type'] === 'GENERAL' && array_key_exists('address', $context) && ! str_contains(json_encode($context), 'Buy cheap'))->twice();
});

test('SCRUM-588: the honeypot log line keeps a keyed hash of the address, never the raw IP', function () {
    Log::spy();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77']);
    smcPost($this, smcGuest(['website' => 'http://spam.example']))->assertOk();

    Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'honeypot')
        && ! array_key_exists('ip', $context)
        && $context['address'] === ClientAddress::key('203.0.113.77')
        && ! str_contains(json_encode($context), '203.0.113.77'))->once();
});

test('what a message is about is kept for a participant', function () {
    $client = User::factory()->adult()->create();
    // SCRUM-583: not anonymous -- an anonymous one is never attached (SupportPageTest).
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'public' => false, 'anonymous' => false]);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'anonymous' => false]);
    $group->users()->attach($client->id, ['anonymous' => false]);

    $this->actingAs($client);
    smcPost($this, smcMessage(['therapy' => $therapy->id]))->assertOk();
    smcPost($this, smcMessage(['session' => $session->id, 'therapy' => $therapy->id]))->assertOk();
    smcPost($this, smcMessage(['group' => $group->id]))->assertOk();

    $abouts = Contact::query()->orderBy('id')->get()->map(fn (Contact $contact) => [$contact->about_type, $contact->about_id])->all();
    expect($abouts)->toBe([
        [$therapy->getMorphClass(), $therapy->id],
        [$session->getMorphClass(), $session->id],
        [$group->getMorphClass(), $group->id],
    ]);
});

test('a session in a group therapy is kept for a member of the group', function () {
    $member = User::factory()->adult()->create();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'anonymous' => false]);
    $group->users()->attach($member->id, ['anonymous' => false]);
    $session = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id]);

    $this->actingAs($member);
    smcPost($this, smcMessage(['session' => $session->id]))->assertOk();
    $this->actingAs(User::factory()->adult()->create());
    smcPost($this, smcMessage(['session' => $session->id]))->assertOk();

    expect(Contact::query()->orderBy('id')->pluck('about_id')->all())->toBe([$session->id, null]);
});

test('what a message is about is dropped, without an error, for someone not in it', function () {
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'public' => false]);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id]);

    $this->actingAs(User::factory()->adult()->create());
    smcPost($this, smcMessage(['therapy' => $therapy->id, 'session' => $session->id, 'group' => $group->id]))->assertOk();
    smcPost($this, smcMessage(['therapy' => 999999]))->assertOk();

    expect(Contact::query()->whereNotNull('about_type')->count())->toBe(0)
        ->and(Contact::count())->toBe(2);
});

test('an urgent help chat is never attached, even for its participant', function () {
    $client = User::factory()->adult()->create();
    $chat = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'public' => false, 'is_help_chat' => true]);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $chat->id]);

    $this->actingAs($client);
    smcPost($this, smcMessage(['therapy' => $chat->id, 'session' => $session->id]))->assertOk();

    expect(Contact::sole()->about_type)->toBeNull();
});

test('a guest\'s message is never about anything', function () {
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id]);

    smcPost($this, smcGuest(['therapy' => $therapy->id]))->assertOk();

    expect(Contact::sole()->about_type)->toBeNull();
});

test('signed-in senders are limited per account, not per address', function () {
    $first = User::factory()->adult()->create();
    $this->actingAs($first);
    foreach (range(1, 5) as $i) {
        smcPost($this, smcMessage())->assertOk();
    }
    smcPost($this, smcMessage())->assertStatus(429);

    // Someone else at the same address (an office, a school), and a guest there, still can.
    $this->actingAs(User::factory()->adult()->create());
    smcPost($this, smcMessage())->assertOk();
    auth()->logout();
    smcPost($this, smcGuest())->assertOk();
});

test('a signed-in sender is limited to 20 a day', function () {
    $this->actingAs(User::factory()->adult()->create());
    foreach (range(1, 4) as $minute) {
        foreach (range(1, 5) as $i) {
            smcPost($this, smcMessage())->assertOk();
        }
        $this->travel(2)->minutes();
    }

    smcPost($this, smcMessage())->assertStatus(429);
    expect(Contact::count())->toBe(20);
});

test('a suspended account can send a message (SCRUM-590; it was refused before)', function () {
    $user = User::factory()->adult()->create();
    $reporter = User::factory()->adult()->create();
    $report = new Report(['description' => 'Seeded.']);
    $report->addedby()->associate($reporter);
    $report->reportable()->associate(Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $reporter->id]));
    $report->save();
    Suspension::query()->forceCreate([
        'user_id' => $user->id, 'report_id' => $report->id, 'scope' => SuspensionScopeEnum::account->value, 'public_reason' => 'Conduct',
        'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);

    // SCRUM-590 (the user's decision): a suspended account can write to support (it was refused before).
    $this->actingAs($user);
    smcPost($this, smcMessage())->assertSuccessful();

    expect(Contact::count())->toBe(1);
});

test('sending is limited to 5 a minute per address', function () {
    foreach (range(1, 5) as $i) {
        smcPost($this, smcGuest())->assertOk();
    }

    smcPost($this, smcGuest())->assertStatus(429);
    expect(Contact::count())->toBe(5);
});

test('sending is limited to 20 a day per address', function () {
    foreach (range(1, 4) as $minute) {
        foreach (range(1, 5) as $i) {
            smcPost($this, smcGuest())->assertOk();
        }
        $this->travel(2)->minutes();
    }

    smcPost($this, smcGuest())->assertStatus(429);
    expect(Contact::count())->toBe(20);

    $this->travel(1)->days();
    smcPost($this, smcGuest())->assertOk();
});

test('the old API route is gone', function () {
    expect(app('router')->getRoutes()->getByName('api.contacts.create'))->toBeNull();

    $this->postJson('/api/contacts', smcGuest())->assertStatus(404);
    expect(Contact::count())->toBe(0);
});
