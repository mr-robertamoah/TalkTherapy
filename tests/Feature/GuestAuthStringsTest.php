<?php

use App\Exceptions\AppException;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Support\FailureResponse;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;

// SCRUM-482 (TT-9.3d): the account emails and the generic failure message are worded from lang/ keys -- the English
// unchanged, any other language picked up once it has the line. Page strings are checked by tests/js (i18n,
// rawTextLint).

test('the password-reset email has Laravel\'s own English, from mail.reset_password.*, and the same link', function () {
    $user = User::factory()->create(['email' => 'reset-me@example.com']);

    $mail = (new ResetPassword('reset-token'))->toMail($user);

    expect($mail->subject)->toBe('Reset Password Notification')
        ->and($mail->introLines)->toBe(['You are receiving this email because we received a password reset request for your account.'])
        ->and($mail->actionText)->toBe('Reset Password')
        ->and($mail->actionUrl)->toBe(url(route('password.reset', ['token' => 'reset-token', 'email' => 'reset-me@example.com'], false)))
        ->and($mail->outroLines)->toBe([
            'This password reset link will expire in '.config('auth.passwords.users.expire').' minutes.',
            'If you did not request a password reset, no further action is required.',
        ]);
});

test('the verification email\'s English is unchanged', function () {
    $mail = (new VerifyEmailNotification)->toMail(User::factory()->unverified()->create());

    expect($mail->subject)->toBe('Verify your email for TalkTherapy')
        ->and($mail->introLines)->toBe([
            'Please confirm this is your email address.',
            'Once it is verified, we can email you session reminders and other updates, you can reset your password if you forget it, and you can start a therapy.',
        ])
        ->and($mail->actionText)->toBe('Verify Email Address')
        ->and($mail->outroLines)->toBe([
            'This link works for 60 minutes. If it has expired, ask for a new one from your profile.',
            'If you did not add this email to a TalkTherapy account, you can ignore this message.',
        ]);
});

test('both emails take a language\'s own lines once it has them', function () {
    Lang::addLines([
        'mail.reset_password.subject' => 'Sesa wo password',
        'mail.verify_email.subject' => 'Hwɛ wo email',
        'mail.verify_email.expiry' => 'Simma :minutes',
    ], 'tw');
    $user = User::factory()->unverified()->create();

    App::setLocale('tw');

    $verify = (new VerifyEmailNotification)->toMail($user);
    expect((new ResetPassword('t'))->toMail($user)->subject)->toBe('Sesa wo password')
        ->and($verify->subject)->toBe('Hwɛ wo email')
        ->and($verify->outroLines[0])->toBe('Simma 60')
        // A line it doesn't have falls back to English.
        ->and($verify->actionText)->toBe('Verify Email Address');
});

test('the generic failure message is common.errors.generic, English unchanged', function () {
    $hidden = new RuntimeException('a secret stack detail');

    expect(FailureResponse::message($hidden, 500))->toBe('Something unfortunate happened. Please try again shortly.')
        ->and(FailureResponse::message(new class('Not allowed.', 403) extends AppException {}, 403))->toBe('Not allowed.');

    Lang::addLines(['common.errors.generic' => 'Biribi ankɔ yie.'], 'tw');
    App::setLocale('tw');

    expect(FailureResponse::message($hidden, 500))->toBe('Biribi ankɔ yie.');
});

test('the password-form limit message is auth.too_many_tries, English unchanged', function () {
    expect(__('auth.too_many_tries'))->toBe('Too many tries. Please wait a minute and try again.');

    Lang::addLines(['auth.too_many_tries' => 'Twɛn kakra.'], 'tw');
    App::setLocale('tw');

    expect(__('auth.too_many_tries'))->toBe('Twɛn kakra.');
});
