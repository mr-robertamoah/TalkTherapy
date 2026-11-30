<?php

// SCRUM-482 (TT-9.3d): the sign-in, sign-up and account-security pages (resources/js/Pages/Auth) and the pieces only they
// show (GoogleSignInButton, OrDivider, PasswordHints). Not in Laravel's `auth` group: that one is worded by the server
// and never shipped to the browser (resources/js/Support/localeMessages.js SERVER_ONLY_GROUPS).
return [
    'fields' => [
        'username' => 'Username',
        'email' => 'Email',
        'password' => 'Password',
        'confirm_password' => 'Confirm Password',
    ],
    'login' => [
        'title' => 'Log in',
        'session_ended' => 'Your session ended. Please sign in again.',
        'use_username' => 'Login with username',
        'remember' => 'Remember me',
        'register_link' => 'Want to register?',
        'forgot_link' => 'Forgot your password?',
        'submit' => 'Log in',
    ],
    'register' => [
        'title' => 'Register',
        'login_link' => 'Already registered?',
        'submit' => 'Register',
    ],
    'forgot_password' => [
        'title' => 'Forgot Password',
        'intro' => 'Forgot your password? No problem. Just let us know your email address and we will email you a password reset link that will allow you to choose a new one.',
        'submit' => 'Email Password Reset Link',
    ],
    'reset_password' => [
        'title' => 'Reset Password',
        'submit' => 'Reset Password',
    ],
    'verify_email' => [
        'title' => 'Email Verification',
        'intro' => "Please verify your email address by opening the link we emailed you. If you can't find it, we can send you another one. You can keep using TalkTherapy meanwhile; with a verified email you also get reminders by email and can reset your password.",
        'link_sent' => "We've sent a new link to your email address.",
        'resend' => 'Resend Verification Email',
        'log_out' => 'Log Out',
    ],
    'confirm_password' => [
        'title' => 'Confirm Password',
        'intro' => 'This is a secure area of the application. Please confirm your password before continuing.',
        'submit' => 'Confirm',
    ],
    'google' => [
        'continue' => 'Continue with Google',
    ],
    'divider' => [
        'or' => 'or',
    ],
    'password_hints' => [
        'length' => 'At least :min characters, with letters and numbers. A few words together work well.',
        'not_identity' => 'Not your username or email.',
        'not_breached' => 'Not one that has turned up in a known data breach.',
    ],
];
