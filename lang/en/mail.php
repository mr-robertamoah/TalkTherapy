<?php

// SCRUM-482 (TT-9.3d): the account emails -- verify your email (App\Notifications\VerifyEmailNotification) and reset
// your password (Laravel's ResetPassword, built in AppServiceProvider). Worded by the server in the recipient's language
// (User::preferredLocale()), so this group is never shipped to the browser (localeMessages.js SERVER_ONLY_GROUPS).
return [
    'verify_email' => [
        'subject' => 'Verify your email for TalkTherapy',
        'confirm' => 'Please confirm this is your email address.',
        'why' => 'Once it is verified, we can email you session reminders and other updates, you can reset your password if you forget it, and you can start a therapy.',
        'action' => 'Verify Email Address',
        'expiry' => 'This link works for :minutes minutes. If it has expired, ask for a new one from your profile.',
        'not_you' => 'If you did not add this email to a TalkTherapy account, you can ignore this message.',
    ],
    'reset_password' => [
        'subject' => 'Reset Password Notification',
        'reason' => 'You are receiving this email because we received a password reset request for your account.',
        'action' => 'Reset Password',
        'expiry' => 'This password reset link will expire in :count minutes.',
        'not_you' => 'If you did not request a password reset, no further action is required.',
    ],
];
