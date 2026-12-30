<?php

use App\Enums\ContactTypeEnum;
use App\Models\Contact;
use App\Models\User;

// The contact messages sent through "Contact us" may hold sensitive details. GET /api/contacts listed every message
// (content, and guests' names and emails) to any signed-in account, and senders could still edit or delete a message
// after sending it. All three routes are gone; only sending (api.contacts.create) remains. SCRUM-560 adds the admin
// inbox that reads them.

function calMessage(array $attributes = []): Contact
{
    Contact::unguard();
    $contact = Contact::create(array_merge([
        'content' => 'Something private about my therapy.',
        'type' => ContactTypeEnum::general->value,
        'name' => 'A Guest',
        'email' => 'guest@example.test',
    ], $attributes));
    Contact::reguard();

    return $contact;
}

test('no signed-in account can list contact messages', function () {
    calMessage();

    $this->actingAs(User::factory()->adult()->create())
        ->getJson('/api/contacts')
        ->assertStatus(405)
        ->assertDontSee('Something private')
        ->assertDontSee('guest@example.test');
});

test('a sender can no longer edit or delete a message after sending it', function () {
    $sender = User::factory()->adult()->create();
    $contact = calMessage(['addedby_type' => User::class, 'addedby_id' => $sender->id, 'name' => null, 'email' => null]);

    $this->actingAs($sender)->postJson("/api/contacts/{$contact->id}", ['content' => 'Changed after sending.'])->assertNotFound();
    $this->actingAs($sender)->deleteJson("/api/contacts/{$contact->id}")->assertNotFound();

    expect($contact->fresh()->content)->toBe('Something private about my therapy.');
});

test('the only contacts route left is sending one', function () {
    $names = collect(app('router')->getRoutes()->getRoutesByName())->keys()->filter(fn ($name) => str_starts_with($name, 'api.contacts'));

    expect($names->values()->all())->toBe(['api.contacts.create']);
});
