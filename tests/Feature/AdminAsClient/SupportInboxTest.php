<?php

use App\Actions\Contact\NotifyContactMessageReceivedAction;
use App\Actions\Contact\ReplyToContactAction;
use App\Actions\Contact\TransitionContactStatusAction;
use App\Enums\ContactStatusEnum;
use App\Exceptions\AdminInvolvedException;
use App\Models\Administrator;
use App\Models\Contact;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\ContactMessageReceivedAdminNotification;
use Illuminate\Support\Facades\Notification;

// SCRUM-587 (M3): a support message from an administrator, a ward, or a counsellor caring for them -- or about a therapy
// they're involved in -- isn't theirs to handle: they aren't alerted, can't reply or change its status, can't open it,
// and the inbox shows it only as "involved" (never found by a search, a type or a day range). Another administrator can.

beforeEach(function () {
    Notification::fake();
    config(['support.email' => 'help@talktherapy.test']);
});

function aasiAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

function aasiContact(?object $sender, ?Therapy $about = null, array $attributes = []): Contact
{
    $contact = Contact::factory()->make(['content' => 'aasi content', 'type' => 'GENERAL', ...$attributes]);
    if ($sender) {
        $contact->forceFill(['name' => null, 'email' => null]);
        $contact->addedby()->associate($sender);
    }
    if ($about) {
        $contact->about()->associate($about);
    }
    $contact->save();

    return $contact->refresh();
}

// [an administrator, the counsellor caring for them, their therapy, a ward]
function aasiCare(): array
{
    $admin = aasiAdmin();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['firstName' => 'Aasicounsellor'])->id]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id, 'counsellor_id' => $counsellor->id]);
    $ward = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);

    return [$admin, $counsellor, $therapy, $ward];
}

test('a message from their counsellor, from a ward, or about their therapy involves them; another administrator not', function () {
    [$admin, $counsellor, $therapy, $ward] = aasiCare();
    $outsider = aasiAdmin();

    foreach ([aasiContact($counsellor->user), aasiContact($counsellor), aasiContact($ward), aasiContact(User::factory()->adult()->create(), $therapy)] as $contact) {
        expect($contact->involvesAdmin($admin))->toBeTrue()
            ->and($contact->involvesAdmin($outsider))->toBeFalse();
    }

    expect(aasiContact(User::factory()->adult()->create())->involvesAdmin($admin))->toBeFalse();
});

test('they are not alerted about it; an uninvolved administrator is', function () {
    [$admin, $counsellor] = aasiCare();
    $outsider = aasiAdmin();

    NotifyContactMessageReceivedAction::new()->execute(aasiContact($counsellor->user), $counsellor->user);

    Notification::assertSentTo($outsider, ContactMessageReceivedAdminNotification::class);
    Notification::assertNotSentTo($admin, ContactMessageReceivedAdminNotification::class);
});

test('they can\'t reply to it, change its status or open it', function () {
    [$admin, $counsellor] = aasiCare();
    $contact = aasiContact($counsellor->user);

    expect(fn () => ReplyToContactAction::new()->execute($admin, $contact, 'aasi reply'))->toThrow(AdminInvolvedException::class, __('admin.involvement.support_message'))
        ->and(fn () => TransitionContactStatusAction::new()->execute($admin, $contact, ContactStatusEnum::handled))->toThrow(AdminInvolvedException::class);

    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))
        ->assertRedirect(route('administrator.support_messages'))
        ->assertSessionHas('failureAlert', __('admin.involvement.support_message'));

    TransitionContactStatusAction::new()->execute(aasiAdmin(), $contact, ContactStatusEnum::handled);
    expect($contact->fresh()->status)->toBe(ContactStatusEnum::handled);
});

test('the inbox shows it only as involved, and a search, type or day range never finds it', function () {
    [$admin, $counsellor] = aasiCare();
    $involved = aasiContact($counsellor->user);
    $other = aasiContact(User::factory()->adult()->create(['firstName' => 'Aasiother']));
    $rows = fn (User $who, string $query = '') => collect($this->actingAs($who)->get(route('administrator.support_messages').$query)->assertOk()->viewData('page')['props']['messages']['data']);

    $row = $rows($admin)->firstWhere('id', $involved->id);
    expect($row['involved'])->toBeTrue()->and($row)->not->toHaveKey('sender')->not->toHaveKey('reference');

    expect($rows($admin, '?search=Aasicounsellor')->pluck('id')->all())->toBe([])
        ->and($rows($admin, '?type=GENERAL')->pluck('id')->all())->toBe([$other->id])
        ->and($rows(aasiAdmin(), '?search=Aasicounsellor')->pluck('id')->all())->toBe([$involved->id]);
});
