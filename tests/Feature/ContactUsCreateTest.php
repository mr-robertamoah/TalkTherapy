<?php

use App\Models\Contact;
use App\Models\Counsellor;
use App\Models\User;

// The footer's Contact Us form posts to a public API route (guests can write too). A caller that names an account
// ("added by") with nobody signed in got a 500 (EnsureAddedbyIsValidAction called isAdmin() on null); it's now refused.
// The route had no rate limit either.

function cucSignIn($test, User $user): void
{
    $test->post('/login', ['username' => $user->username, 'password' => 'password']);
    app('auth')->forgetGuards();
}

// As the browser sends it: the session cookie on a same-site API call, no auth middleware on the route.
function cucPost($test, array $data)
{
    return $test->withHeaders(['Referer' => config('app.url'), 'Origin' => config('app.url')])
        ->postJson(route('api.contacts.create'), $data);
}

function cucMessage(array $overrides = []): array
{
    return array_merge(['content' => 'A question about sessions.', 'type' => 'GENERAL'], $overrides);
}

test('a signed-in person can send a message as their own account', function () {
    $user = User::factory()->create();
    cucSignIn($this, $user);

    cucPost($this, cucMessage(['addedbyType' => 'User', 'addedbyId' => $user->id]))->assertOk();

    $contact = Contact::sole();
    expect($contact->addedby_type)->toBe(User::class)
        ->and($contact->addedby_id)->toBe($user->id);
});

test('a counsellor can send a message as their counsellor profile', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    cucSignIn($this, $counsellor->user);

    cucPost($this, cucMessage(['addedbyType' => 'Counsellor', 'addedbyId' => $counsellor->id]))->assertOk();

    expect(Contact::sole()->addedby_id)->toBe($counsellor->id);
});

test('a signed-in person can\'t send a message as someone else', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    cucSignIn($this, $user);

    cucPost($this, cucMessage(['addedbyType' => 'User', 'addedbyId' => $other->id]))->assertStatus(422);

    expect(Contact::count())->toBe(0);
});

test('a guest can send a message with a name and email', function () {
    cucPost($this, cucMessage(['name' => 'Ama', 'email' => 'ama@example.com']))->assertOk();

    expect(Contact::sole()->addedby_id)->toBeNull();
});

test('a guest naming an account is refused, not a server error', function () {
    $user = User::factory()->create();

    cucPost($this, cucMessage(['name' => 'Ama', 'email' => 'ama@example.com', 'addedbyType' => 'User', 'addedbyId' => $user->id]))
        ->assertStatus(422);

    expect(Contact::count())->toBe(0);
});

test('the public form is rate limited', function () {
    foreach (range(1, 5) as $i) {
        cucPost($this, cucMessage(['name' => 'Ama', 'email' => 'ama@example.com']))->assertOk();
    }

    cucPost($this, cucMessage(['name' => 'Ama', 'email' => 'ama@example.com']))->assertStatus(429);
});
