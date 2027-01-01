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
    // SCRUM-586: the required tick box on the sign-up forms (TermsAgreementCheckbox: Register, GoogleFinishSignUp). The
    // sentence is split around its two links, never one line with markup in it.
    'terms_agreement' => [
        'start' => 'I agree to the',
        'terms_link' => 'Terms of service',
        'and' => 'and',
        'privacy_link' => 'Privacy policy',
        'end' => '.',
        'new_tab' => '(opens in a new tab)',
        'required' => 'To create an account, tick the box to agree to the Terms of service and Privacy policy.',
    ],
    // SCRUM-586: asked once of someone signed in who hasn't agreed to the current Terms of service (AcceptTerms.vue).
    'accept_terms' => [
        'title' => 'Terms of service',
        'heading_new' => "We've published our Terms of service",
        'heading_updated' => "We've updated our Terms of service",
        'intro_new' => 'To keep using TalkTherapy, please read and agree to our Terms of service. They explain what TalkTherapy is, what you can expect from it, and what it expects from you.',
        'intro_updated' => 'To keep using TalkTherapy, please read and agree to the new version of our Terms of service.',
        'version' => 'Version :version, effective :date.',
        'read_terms' => 'Read the Terms of service',
        'read_privacy' => 'Read the Privacy policy',
        'new_tab' => '(opens in a new tab)',
        'agree_label' => 'I agree to the Terms of service and Privacy policy.',
        'submit' => 'Agree and continue',
        'required' => 'Tick the box to agree to the Terms of service and Privacy policy.',
        // :button is the help-now button's own label (safety.help_now.button), passed in by the page.
        'meanwhile' => 'Until you agree, you can still sign out, get help and support, and use ":button".',
        'sign_out' => 'Sign out',
        // Split around the link, never one line with markup in it.
        'decline_start' => "Don't want to agree?",
        'decline_link' => 'Download a copy of your data',
        'decline_end' => ', or close your account below.',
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
    // SCRUM-574 (SCRUM-573): the link in an invite to an account an administrator created (AcceptInvite.vue).
    'accept_invite' => [
        'title' => 'Set your password',
        'intro' => 'An administrator created a TalkTherapy account for you. Choose a password to start using it -- this also confirms your email address.',
        'submit' => 'Set password',
        'sign_in' => 'Go to sign in',
        'invalid' => "This link has expired or isn't valid. Ask your administrator for a new link.",
        'already_set_up' => 'This account already has a password. Sign in with it, or use "Forgot your password?" on the sign-in page.',
        'done' => 'Your password is set and your email address is confirmed. You can sign in now.',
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
