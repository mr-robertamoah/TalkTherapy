<?php

use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use App\Models\User;
use App\Notifications\OrganizationContactEmailChangedNotification;
use App\Notifications\OrganizationPayoutAccountChangedForFormerContactNotification;
use App\Notifications\OrganizationRosterChangedNotification;
use App\Support\SupportEmail;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;

// SCRUM-579 (SCRUM-560 M1): one support address, from config, falling back to the default from-address.

// The personal address the privacy page used to hard-code. Split so this file doesn't trip its own guard.
function sup1PersonalAddress(): string
{
    return 'robertamoah.dev'.'@'.'gmail.com';
}

function sup1MailText(MailMessage $mail): string
{
    return implode("\n", [...$mail->introLines, ...$mail->outroLines]);
}

/**
 * @return list<string>
 */
function sup1FilesUnder(string $path): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

test('the configured support address is used when it is a valid address', function () {
    config(['support.email' => 'help@talktherapy.test', 'mail.from.address' => 'noreply@talktherapy.test']);

    expect(SupportEmail::address())->toBe('help@talktherapy.test');
});

test('the support address falls back to the default from-address when unset, empty or invalid', function (mixed $configured) {
    config(['support.email' => $configured, 'mail.from.address' => 'noreply@talktherapy.test']);

    expect(SupportEmail::address())->toBe('noreply@talktherapy.test');
})->with([
    'unset' => [null],
    'empty' => [''],
    'not an address' => ['not-an-email'],
    'not a string' => [['help@talktherapy.test']],
]);

test('the privacy page gets the configured support address and never the old personal one', function () {
    config(['support.email' => 'help@talktherapy.test']);

    $response = $this->get(route('privacy'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Privacy')->where('supportEmail', 'help@talktherapy.test'));

    expect(json_encode($response->viewData('page')['props']))->not->toContain(sup1PersonalAddress());
});

test('the privacy page falls back to the default from-address when no support address is set', function () {
    config(['support.email' => null, 'mail.from.address' => 'noreply@talktherapy.test']);

    $this->get(route('privacy'))->assertInertia(fn ($page) => $page->where('supportEmail', 'noreply@talktherapy.test'));
});

test('the organisation security emails name the support address, not the from-address', function () {
    config(['support.email' => 'help@talktherapy.test', 'mail.from.address' => 'noreply@talktherapy.test']);
    $organization = Organization::factory()->create();
    $subject = User::factory()->create();
    $event = new OrganizationAdminEvent(['action' => OrganizationAdminEvent::REMOVED, 'from_role' => 'admin']);
    $notifiable = (new AnonymousNotifiable)->route('mail', 'former@talktherapy.test');

    $mails = [
        (new OrganizationContactEmailChangedNotification($organization, 'old@talktherapy.test'))->toMail($notifiable),
        (new OrganizationPayoutAccountChangedForFormerContactNotification($organization))->toMail($notifiable),
        (new OrganizationRosterChangedNotification($organization, $subject, $event, null, false))->toMail($notifiable),
    ];

    foreach ($mails as $mail) {
        expect(sup1MailText($mail))->toContain('contact TalkTherapy support straight away at help@talktherapy.test.')
            ->not->toContain('noreply@talktherapy.test');
    }
});

test('the old personal address is gone from the frontend, the views and the translations', function () {
    $files = [...sup1FilesUnder(resource_path('js')), ...sup1FilesUnder(resource_path('views')), ...sup1FilesUnder(lang_path())];

    expect($files)->not->toBeEmpty();
    foreach ($files as $file) {
        expect(file_get_contents($file))->not->toContain(sup1PersonalAddress(), "found in {$file}");
    }
});
