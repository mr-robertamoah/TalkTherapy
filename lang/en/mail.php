<?php

// SCRUM-482 (TT-9.3d): the account emails -- verify your email (App\Notifications\VerifyEmailNotification) and reset
// your password (Laravel's ResetPassword, built in AppServiceProvider). Worded by the server in the recipient's language
// (User::preferredLocale()), so this group is never shipped to the browser (localeMessages.js SERVER_ONLY_GROUPS).
return [
    // SCRUM-486: the words every notification email's layout adds around its lines
    // (resources/views/vendor/notifications/email.blade.php) -- Laravel's own English, as real keys.
    'layout' => [
        'hello' => 'Hello!',
        'whoops' => 'Whoops!',
        'regards' => 'Regards',
        'trouble_clicking' => "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:",
    ],
    // SCRUM-583: the line an email adds after saying "contact support" (App\Support\SupportPage::mailLine) -- the link follows.
    'support' => [
        'line' => 'To contact TalkTherapy support, use the form at',
    ],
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
    // SCRUM-574 (SCRUM-573): an account a super administrator created -- set your own password (App\Notifications\
    // AccountInviteNotification).
    'account_invite' => [
        'subject' => 'Your TalkTherapy account is ready',
        'intro' => 'An administrator at TalkTherapy has created an account for you. Choose a password to start using it -- this also confirms your email address.',
        'username' => 'Your username is :username. You can sign in with it or with this email address.',
        'action' => 'Set your password',
        'expiry_days' => 'This link works for :count day. If it has expired, ask your administrator for a new one.|This link works for :count days. If it has expired, ask your administrator for a new one.',
        'expiry_hours' => 'This link works for :count hours. If it has expired, ask your administrator for a new one.',
        'not_you' => 'If you weren\'t expecting this, you can ignore it -- nobody can use the account until a password is set.',
    ],
    // SCRUM-581 (SCRUM-560 M3): a support message arrived (App\Notifications\ContactMessageConfirmationNotification).
    // Never the message's words.
    'support_confirmation' => [
        'subject' => 'We received your message (:reference)',
        'greeting' => 'Hello :name,',
        'received' => 'Thank you for contacting TalkTherapy. We have received your message (:type). Its reference is :reference.',
        'quote' => 'Please mention this reference if you write to us about it. We read every message and will reply by email.',
        'address' => 'You can also email us at :email.',
        'action' => 'Visit the support page',
        'not_you' => 'If you did not send a message to TalkTherapy, you can ignore this email -- someone may have typed your address by mistake.',
    ],
    // SCRUM-582 (SCRUM-560 M4): an administrator's reply to a support message (App\Notifications\ContactReplyNotification),
    // signed by the team, never by the administrator.
    'support_reply' => [
        'subject' => 'TalkTherapy support replied to your message :reference',
        'greeting' => 'Hello :name!',
        'intro' => 'Here is our reply to your message :reference (:type):',
        'your_message' => 'You wrote to us:',
        'action' => 'Write to us again',
        'reply_to' => 'You can also reply to this email. Please keep the reference in the subject so we can find your message.',
        'signature' => 'TalkTherapy support',
        // Shown to the administrator above the reply form (AdminSupportMessageController): such an email leaves out the
        // sender's message and name.
        'unverified_guest' => 'This address was typed by a guest and has not been verified. The email won\'t repeat their message.',
        'unverified_account' => 'This account\'s email address has not been verified. The email won\'t repeat their message.',
    ],
];
