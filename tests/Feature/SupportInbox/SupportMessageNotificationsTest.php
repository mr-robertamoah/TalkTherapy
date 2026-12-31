<?php

use App\Enums\AdministratorTypeEnum;
use App\Models\Administrator;
use App\Models\Contact;
use App\Models\User;
use App\Notifications\ContactMessageConfirmationNotification;
use App\Notifications\ContactMessageReceivedAdminNotification;
use App\Support\NotificationCenter;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// SCRUM-581 (SCRUM-560 M3): after a support message is stored -- a confirmation to the sender (a guest's address at most
// a few times a day, never their words) and an alert to the administrators (in the app for every type, by email for HELP
// only, the support address when nobody can be emailed; type and reference only). Never for the honeypot; a failure never
// fails the request. Helpers are file-local and smn-prefixed (--parallel).

const SMN_CONTENT = 'My private words about a login problem.';

function smnAdmin(array $attributes = []): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create($attributes);
}

function smnPost($test, array $data)
{
    return $test->postJson(route('support.messages.store'), $data);
}

function smnGuest(array $overrides = []): array
{
    return array_merge(['content' => SMN_CONTENT, 'type' => 'GENERAL', 'name' => 'Ama Mensah', 'email' => 'ama@example.com'], $overrides);
}

// Everything a mail says, as one string.
function smnMailText(MailMessage $mail): string
{
    return implode("\n", [$mail->subject, $mail->greeting, ...$mail->introLines, $mail->actionText, $mail->actionUrl, ...$mail->outroLines]);
}

beforeEach(function () {
    config(['support.email' => 'help@talktherapy.test']);
});

test('a signed-in sender is emailed a confirmation with the reference, the support address and the support page', function () {
    Notification::fake();
    $user = User::factory()->adult()->create();

    $this->actingAs($user);
    smnPost($this, ['content' => SMN_CONTENT, 'type' => 'HELP'])->assertOk();

    $contact = Contact::sole();
    Notification::assertSentTo($user, ContactMessageConfirmationNotification::class, function ($notification, array $channels) use ($user, $contact) {
        $text = smnMailText($notification->toMail($user));

        return $channels === ['mail']
            && str_contains($text, $contact->reference)
            && str_contains($text, 'Problem using TalkTherapy')
            && str_contains($text, 'help@talktherapy.test')
            && str_contains($text, url('/support').'#contact')
            && ! str_contains($text, SMN_CONTENT);
    });
    Notification::assertSentOnDemandTimes(ContactMessageConfirmationNotification::class, 0);
});

test('a guest is emailed at the address they typed, without their words or the name they typed', function () {
    Notification::fake();

    smnPost($this, smnGuest())->assertOk();

    $contact = Contact::sole();
    Notification::assertSentOnDemand(ContactMessageConfirmationNotification::class, function ($notification, array $channels, AnonymousNotifiable $notifiable) use ($contact) {
        $text = smnMailText($notification->toMail($notifiable));

        return $notifiable->routes['mail'] === 'ama@example.com'
            && str_contains($text, $contact->reference)
            && str_contains($text, 'help@talktherapy.test')
            && ! str_contains($text, SMN_CONTENT)
            && ! str_contains($text, 'Ama Mensah');
    });
});

test('a guest address gets 3 confirmations a day, whatever its case; later messages are still stored', function () {
    Notification::fake();

    foreach (['ama@example.com', 'AMA@example.com', 'Ama@Example.com', 'ama@example.com'] as $email) {
        smnPost($this, smnGuest(['email' => $email]))->assertOk();
    }

    expect(Contact::count())->toBe(4);
    Notification::assertSentOnDemandTimes(ContactMessageConfirmationNotification::class, 3);

    // Another address has its own count; and the next day the first is confirmed again.
    smnPost($this, smnGuest(['email' => 'kofi@example.com']))->assertOk();
    Notification::assertSentOnDemandTimes(ContactMessageConfirmationNotification::class, 4);

    $this->travel(25)->hours();
    smnPost($this, smnGuest())->assertOk();
    Notification::assertSentOnDemandTimes(ContactMessageConfirmationNotification::class, 5);
});

test('the guest cap follows the config', function () {
    Notification::fake();
    config(['support.guest_confirmations_per_day' => 1]);

    smnPost($this, smnGuest())->assertOk();
    smnPost($this, smnGuest())->assertOk();

    Notification::assertSentOnDemandTimes(ContactMessageConfirmationNotification::class, 1);
});

test('an account whose email is not verified is capped like a guest address; a verified one is not', function () {
    Notification::fake();
    $unverified = User::factory()->adult()->unverified()->create();
    $verified = User::factory()->adult()->create();

    $this->actingAs($unverified);
    foreach (range(1, 4) as $i) {
        smnPost($this, ['content' => SMN_CONTENT, 'type' => 'GENERAL'])->assertOk();
    }
    $this->actingAs($verified);
    foreach (range(1, 4) as $i) {
        smnPost($this, ['content' => SMN_CONTENT, 'type' => 'GENERAL'])->assertOk();
    }

    Notification::assertSentToTimes($unverified, ContactMessageConfirmationNotification::class, 3);
    Notification::assertSentToTimes($verified, ContactMessageConfirmationNotification::class, 4);
});

test('the honeypot sends nothing to anyone', function () {
    Notification::fake();
    smnAdmin();

    smnPost($this, smnGuest(['website' => 'http://spam.example', 'type' => 'HELP']))->assertOk();

    expect(Contact::count())->toBe(0);
    Notification::assertNothingSent();
});

test('every administrator gets an in-app alert of every type: type and reference, never the words or the sender', function (string $type, string $label) {
    Notification::fake();
    $admins = [smnAdmin(), smnAdmin()];

    smnPost($this, smnGuest(['type' => $type]))->assertOk();

    $contact = Contact::sole();
    foreach ($admins as $admin) {
        Notification::assertSentTo($admin, ContactMessageReceivedAdminNotification::class, function ($notification, array $channels) use ($admin, $contact, $label, $type) {
            $data = $notification->toArray($admin);
            $entry = ContactMessageReceivedAdminNotification::present($data);
            $text = json_encode($data).' '.$entry->title.' '.$entry->message;

            return in_array('database', $channels, true)
                && in_array('mail', $channels, true) === ($type === 'HELP')
                && str_contains($entry->message, $contact->reference)
                && str_contains($entry->message, $label)
                && $entry->url === route('administrator.support_messages.show', ['contact' => $contact->id])
                && ! str_contains($text, SMN_CONTENT) && ! str_contains($text, 'Ama Mensah') && ! str_contains($text, 'ama@example.com');
        });
    }
})->with([
    ['HELP', 'Problem using TalkTherapy'],
    ['GENERAL', 'General question'],
    ['SUGGESTION', 'Suggestion'],
    ['SPONSORSHIP', 'Sponsorship or partnership'],
]);

test('the HELP email to administrators carries the reference and a link, never the words or the sender', function () {
    $admin = smnAdmin();
    $contact = Contact::factory()->create(['type' => 'HELP', 'content' => SMN_CONTENT, 'name' => 'Ama Mensah', 'email' => 'ama@example.com']);

    $text = smnMailText((new ContactMessageReceivedAdminNotification($contact->id, 'HELP'))->toMail($admin));

    expect($text)->toContain($contact->reference)
        ->toContain(route('administrator.support_messages.show', ['contact' => $contact->id]))
        ->not->toContain(SMN_CONTENT)->not->toContain('Ama Mensah')->not->toContain('ama@example.com');
});

test('an administrator whose email is not verified gets the alert in the app only', function () {
    Notification::fake();
    $verified = smnAdmin();
    $unverified = smnAdmin(['email_verified_at' => null]);

    smnPost($this, smnGuest(['type' => 'HELP']))->assertOk();

    Notification::assertSentTo($verified, ContactMessageReceivedAdminNotification::class, fn ($n, array $channels) => $channels === ['database', 'mail']);
    Notification::assertSentTo($unverified, ContactMessageReceivedAdminNotification::class, fn ($n, array $channels) => $channels === ['database']);
    // One administrator can be emailed: the support address isn't.
    Notification::assertSentOnDemandTimes(ContactMessageReceivedAdminNotification::class, 0);
});

test('with no administrators, a HELP message is emailed to the support address; other types are not', function () {
    Notification::fake();

    smnPost($this, smnGuest(['type' => 'GENERAL']))->assertOk();
    Notification::assertSentOnDemandTimes(ContactMessageReceivedAdminNotification::class, 0);

    smnPost($this, smnGuest(['type' => 'HELP']))->assertOk();
    Notification::assertSentOnDemand(ContactMessageReceivedAdminNotification::class, function ($notification, array $channels, AnonymousNotifiable $notifiable) {
        return $notifiable->routes['mail'] === 'help@talktherapy.test' && $channels === ['mail'];
    });
});

test('when no administrator has a verified email, a HELP message also goes to the support address', function () {
    Notification::fake();
    $admin = smnAdmin(['email_verified_at' => null]);

    smnPost($this, smnGuest(['type' => 'HELP']))->assertOk();

    Notification::assertSentTo($admin, ContactMessageReceivedAdminNotification::class, fn ($n, array $channels) => $channels === ['database']);
    Notification::assertSentOnDemand(ContactMessageReceivedAdminNotification::class, fn ($n, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'help@talktherapy.test');
});

test('an administrator who sends a message is not alerted of it; the other administrators are', function () {
    Notification::fake();
    $sender = smnAdmin();
    $other = smnAdmin();

    $this->actingAs($sender);
    smnPost($this, ['content' => SMN_CONTENT, 'type' => 'HELP'])->assertOk();

    Notification::assertNotSentTo($sender, ContactMessageReceivedAdminNotification::class);
    Notification::assertSentTo($other, ContactMessageReceivedAdminNotification::class);
    Notification::assertSentTo($sender, ContactMessageConfirmationNotification::class);
});

test('the alert is shown only to administrators in the notification center', function () {
    expect(NotificationCenter::ADMIN_ONLY)->toContain(ContactMessageReceivedAdminNotification::class)
        ->and(NotificationCenter::SUPER_ADMIN_ONLY)->not->toContain(ContactMessageReceivedAdminNotification::class);
});

test('the alert really lands in an administrator\'s notification center', function () {
    $admin = smnAdmin();

    smnPost($this, smnGuest(['type' => 'SUGGESTION']))->assertOk();

    $contact = Contact::sole();
    $row = NotificationCenter::query($admin)->sole();
    $entry = NotificationCenter::present($row);
    expect($entry['title'])->toBe('New support message')
        ->and($entry['message'])->toBe("A support message (Suggestion) arrived: {$contact->reference}.")
        ->and($entry['url'])->toBe(route('administrator.support_messages.show', ['contact' => $contact->id]));
});

test('an alert queued for a message that has since been deleted is not sent', function () {
    $admin = smnAdmin();
    $contact = Contact::factory()->create(['type' => 'HELP']);
    $notification = new ContactMessageReceivedAdminNotification($contact->id, 'HELP');
    $contact->delete();

    expect($notification->shouldSend($admin, 'database'))->toBeFalse();
});

test('a confirmation or alert that fails to send never fails the request, and is logged without the words', function () {
    Log::spy();
    smnAdmin();
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('mail server down'));

    smnPost($this, smnGuest(['type' => 'HELP']))->assertOk();
    $this->actingAs(User::factory()->adult()->create());
    smnPost($this, ['content' => SMN_CONTENT, 'type' => 'HELP'])->assertOk();

    expect(Contact::count())->toBe(2);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($message, 'confirmation')
        && ! str_contains(json_encode($context), SMN_CONTENT))->atLeast()->once();
});

// Review fixes.

test('one inbox under other spellings shares the guest cap: a +tag, Gmail dots, googlemail.com, quotes', function () {
    Notification::fake();
    config(['support.guest_confirmations_per_day' => 3]);

    foreach (['Ama.Mensah@gmail.com', 'ama.mensah+support@gmail.com', 'amamensah@googlemail.com', '"ama.mensah"@gmail.com'] as $email) {
        smnPost($this, smnGuest(['email' => $email]))->assertOk();
    }

    expect(Contact::count())->toBe(4);
    Notification::assertSentOnDemandTimes(ContactMessageConfirmationNotification::class, 3);
    // Sent to the address as typed, not the normalised one.
    Notification::assertSentOnDemand(ContactMessageConfirmationNotification::class, fn ($n, $c, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'ama.mensah+support@gmail.com');
});

test('a +tag outside Gmail shares the cap too, but dots there are a different address', function () {
    Notification::fake();
    config(['support.guest_confirmations_per_day' => 1]);

    smnPost($this, smnGuest(['email' => 'ama@example.com']))->assertOk();
    smnPost($this, smnGuest(['email' => 'ama+x@example.com']))->assertOk();
    smnPost($this, smnGuest(['email' => 'a.ma@example.com']))->assertOk();

    Notification::assertSentOnDemandTimes(ContactMessageConfirmationNotification::class, 2);
});

test('guest confirmations stop at the global daily cap; messages are still stored and a warning is logged without the address', function () {
    Notification::fake();
    Log::spy();
    config(['support.guest_confirmations_global_per_day' => 2]);

    foreach (['a1@example.com', 'a2@example.com', 'a3@example.com'] as $email) {
        smnPost($this, smnGuest(['email' => $email]))->assertOk();
    }
    $unverified = User::factory()->adult()->unverified()->create();
    $verified = User::factory()->adult()->create();
    $this->actingAs($unverified);
    smnPost($this, ['content' => SMN_CONTENT, 'type' => 'GENERAL'])->assertOk();
    $this->actingAs($verified);
    smnPost($this, ['content' => SMN_CONTENT, 'type' => 'GENERAL'])->assertOk();

    expect(Contact::count())->toBe(5);
    Notification::assertSentOnDemandTimes(ContactMessageConfirmationNotification::class, 2);
    Notification::assertNotSentTo($unverified, ContactMessageConfirmationNotification::class);
    // A verified account address isn't counted against it.
    Notification::assertSentTo($verified, ContactMessageConfirmationNotification::class);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($message, 'unverified addresses')
        && ! str_contains(json_encode($context), '@example.com'))->atLeast()->once();
});

test('a HELP message still succeeds when no administrator is verified and emailing the support address fails', function () {
    Log::spy();
    $admin = smnAdmin(['email_verified_at' => null]);
    Event::listen(NotificationSending::class, function (NotificationSending $event) {
        if ($event->notifiable instanceof AnonymousNotifiable && $event->notification instanceof ContactMessageReceivedAdminNotification) {
            throw new RuntimeException('mail server down');
        }
    });

    smnPost($this, smnGuest(['type' => 'HELP']))->assertOk();

    expect(Contact::count())->toBe(1)
        ->and(NotificationCenter::query($admin)->count())->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'support address'))->once();
});

test('a confirmation queued for a message that has since been deleted is not sent', function () {
    $contact = Contact::factory()->create(['type' => 'GENERAL']);
    $notification = new ContactMessageConfirmationNotification($contact->id, 'GENERAL');
    $contact->delete();

    expect($notification->shouldSend(new AnonymousNotifiable, 'mail'))->toBeFalse();
});

test('the confirmation greets by name only an account with a verified email', function () {
    $verified = User::factory()->adult()->create(['firstName' => 'Verified', 'lastName' => 'Smnname']);
    $unverified = User::factory()->adult()->unverified()->create(['firstName' => 'Unproven', 'lastName' => 'Smnname']);
    $contact = Contact::factory()->create();
    $notification = new ContactMessageConfirmationNotification($contact->id, 'GENERAL');

    $verifiedMail = $notification->toMail($verified);
    $unverifiedMail = $notification->toMail($unverified);

    expect($verifiedMail->greeting)->toContain('Verified')
        ->and(smnMailText($verifiedMail))->not->toContain(__('mail.support_confirmation.not_you'))
        ->and(smnMailText($unverifiedMail))->not->toContain('Unproven')
        ->and(smnMailText($unverifiedMail))->toContain(__('mail.support_confirmation.not_you'));
});
