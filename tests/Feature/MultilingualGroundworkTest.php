<?php

use App\Models\User;
use App\Support\ReviewGatedTranslator;
use Database\Seeders\LocaleDemoSeeder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Mail;

// SCRUM-486 (TT-9.3h groundwork, SCRUM-53): the server-side safety/legal review gate (App\Support\ReviewGatedTranslator)
// and the account emails in the recipient's language. Real Twi/French lines don't exist yet, so these add test-only
// ones with Lang::addLines and enable the language through config.

function mlgEnable(string ...$locales): void
{
    config()->set('locales.enabled', ['en', ...$locales]);
}

function mlgAddFrenchLines(): void
{
    Lang::addLines([
        'safety.help_now.button' => "J'ai besoin d'aide",
        'legal.mlg_line' => 'Texte juridique',
        'common.locale.label' => 'Langue',
    ], 'fr');
    Lang::addLines(['legal.mlg_line' => 'Legal text'], 'en');
}

// The emails the array mailer took, as [subject, html].
function mlgSentMails(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => [$sent->getOriginalMessage()->getSubject(), $sent->getOriginalMessage()->getHtmlBody()])
        ->values()->all();
}

test('the translator is the review-gated one', function () {
    expect(app('translator'))->toBeInstanceOf(ReviewGatedTranslator::class)
        ->and(app('translator')->getFallback())->toBe('en');
});

test('safety and legal lines stay English in a language not reviewed for them; other lines do not', function () {
    mlgAddFrenchLines();
    App::setLocale('fr');

    expect(__('safety.help_now.button'))->toBe('I need help now')
        ->and(trans('legal.mlg_line'))->toBe('Legal text')
        ->and(Lang::get('safety.help_now.button'))->toBe('I need help now')
        ->and(__('common.locale.label'))->toBe('Langue');

    // Asked for by name from an English request (as a queued mail might), too.
    App::setLocale('en');
    expect(Lang::get('safety.help_now.button', [], 'fr'))->toBe('I need help now')
        ->and(Lang::get('common.locale.label', [], 'fr'))->toBe('Langue');
});

test('a reviewed language gets its own safety or legal lines, each flag on its own', function () {
    mlgAddFrenchLines();
    App::setLocale('fr');

    config()->set('locales.supported.fr.safety_reviewed', true);
    expect(__('safety.help_now.button'))->toBe("J'ai besoin d'aide")
        ->and(__('legal.mlg_line'))->toBe('Legal text');

    config()->set('locales.supported.fr.legal_reviewed', true);
    expect(__('legal.mlg_line'))->toBe('Texte juridique');
});

test('the gate fails closed: an unknown language, or a flag that is not exactly true, gets English', function () {
    Lang::addLines(['safety.help_now.button' => 'Hilfe'], 'de');
    App::setLocale('de');
    expect(__('safety.help_now.button'))->toBe('I need help now');

    mlgAddFrenchLines();
    App::setLocale('fr');
    config()->set('locales.supported.fr.safety_reviewed', 'yes');
    expect(__('safety.help_now.button'))->toBe('I need help now');

    config()->set('locales.supported.fr', ['label' => 'Français']);
    expect(__('safety.help_now.button'))->toBe('I need help now');
});

test('a safety/ folder group and trans_choice are gated too, the plural picked by English rules', function () {
    Lang::addLines(['safety/numbers.mlg_heading' => 'In danger'], 'en');
    Lang::addLines(['safety/numbers.mlg_heading' => 'En danger'], 'fr');
    Lang::addLines(['safety.mlg_calls' => '{0} No calls|{1} :count call|[2,*] :count calls'], 'en');
    Lang::addLines(['safety.mlg_calls' => '{0} Aucun appel|{1} :count appel|[2,*] :count appels'], 'fr');
    App::setLocale('fr');

    expect(__('safety/numbers.mlg_heading'))->toBe('In danger')
        ->and(trans_choice('safety.mlg_calls', 0))->toBe('No calls')
        ->and(trans_choice('safety.mlg_calls', 3))->toBe('3 calls')
        ->and(Lang::choice('safety.mlg_calls', 1))->toBe('1 call');

    config()->set('locales.supported.fr.safety_reviewed', true);
    expect(__('safety/numbers.mlg_heading'))->toBe('En danger')
        ->and(trans_choice('safety.mlg_calls', 3))->toBe('3 appels');
});

test('a group merely starting with safety or legal is not gated', function () {
    Lang::addLines(['safetynet.mlg_line' => 'Filet'], 'fr');
    App::setLocale('fr');

    expect(__('safetynet.mlg_line'))->toBe('Filet')
        ->and(app('translator')->isGated('safety.x', 'fr'))->toBeTrue()
        ->and(app('translator')->isGated('legal.x', 'tw'))->toBeTrue()
        ->and(app('translator')->isGated('safety.x', 'en'))->toBeFalse()
        ->and(app('translator')->isGated('common.x', 'fr'))->toBeFalse();
});

test('a notification mail is gated too: a safety line in an unreviewed recipient language is English', function () {
    mlgAddFrenchLines();
    mlgEnable('fr');
    $user = User::factory()->create();
    $user->forceFill(['locale' => 'fr'])->save();

    $user->notify(new class extends Notification
    {
        public function via(object $notifiable): array
        {
            return ['mail'];
        }

        public function toMail(object $notifiable): MailMessage
        {
            return (new MailMessage)->subject(__('common.locale.label'))->line(__('safety.help_now.button'));
        }
    });

    [[$subject, $html]] = mlgSentMails();
    expect($subject)->toBe('Langue')->and($html)->toContain('I need help now')->not->toContain('besoin');
});

test('the verification and password-reset emails are sent in the recipient\'s enabled language', function () {
    Lang::addLines([
        'mail.verify_email.subject' => 'Vérifiez votre adresse e-mail',
        'mail.reset_password.subject' => 'Réinitialisation du mot de passe',
        'mail.layout.hello' => 'Bonjour !',
        'mail.layout.regards' => 'Cordialement',
    ], 'fr');
    mlgEnable('fr');
    $user = User::factory()->unverified()->create();
    $user->forceFill(['locale' => 'fr'])->save();

    $user->sendEmailVerificationNotification();
    $user->sendPasswordResetNotification('mlg-token');

    $mails = mlgSentMails();
    expect(array_column($mails, 0))->toBe(['Vérifiez votre adresse e-mail', 'Réinitialisation du mot de passe'])
        ->and($mails[0][1])->toContain('Bonjour !')->toContain('Cordialement')
        // A line French doesn't have yet is English.
        ->and($mails[0][1])->toContain('Verify Email Address')
        ->and($mails[1][1])->toContain('Bonjour !')
        // The request that sent them is untouched.
        ->and(App::getLocale())->toBe('en');
});

test('a saved language that is not enabled, or none, gets the English emails', function (?string $locale) {
    Lang::addLines(['mail.verify_email.subject' => 'Vérifiez votre adresse e-mail', 'mail.layout.hello' => 'Bonjour !'], 'fr');
    Lang::addLines(['mail.verify_email.subject' => 'Hwɛ wo email'], 'tw');
    mlgEnable('tw');
    $user = User::factory()->unverified()->create();
    $user->forceFill(['locale' => $locale])->save();

    $user->sendEmailVerificationNotification();

    [[$subject, $html]] = mlgSentMails();
    expect($subject)->toBe('Verify your email for TalkTherapy')
        ->and($html)->toContain('Hello!')->toContain('Regards')->not->toContain('Bonjour');
})->with([
    'not enabled' => 'fr',
    'none saved' => null,
]);

test('the email layout\'s English is unchanged now that it is worded from mail.layout.*', function () {
    $user = User::factory()->unverified()->create();

    $user->sendEmailVerificationNotification();

    [[, $html]] = mlgSentMails();
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES);
    expect($text)->toContain('Hello!')
        ->toContain('Regards,')
        ->toContain("If you're having trouble clicking the \"Verify Email Address\" button, copy and paste the URL below\ninto your web browser:");
});

test('the locale demo accounts seed once, with Twi and French saved, English until those are enabled', function () {
    $this->seed(LocaleDemoSeeder::class);
    $this->seed(LocaleDemoSeeder::class);

    $twi = User::query()->where('username', 'locale_twi_demo')->sole();
    $french = User::query()->where('username', 'locale_french_demo')->sole();

    expect($twi->locale)->toBe('tw')
        ->and($french->locale)->toBe('fr')
        ->and(Hash::check('password', $twi->password))->toBeTrue()
        ->and($twi->hasVerifiedEmail())->toBeTrue()
        ->and($twi->preferredLocale())->toBeNull();

    mlgEnable('tw', 'fr');
    expect($twi->preferredLocale())->toBe('tw')->and($french->preferredLocale())->toBe('fr');
});
