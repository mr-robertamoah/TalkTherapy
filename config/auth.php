<?php

use App\Models\User;

// SCRUM-574: the account invite's lifetime in minutes (the `invites` broker below) -- under an hour, or not a number, is
// 7 days, so a mistyped value never makes the links useless.
$inviteExpireMinutes = (int) env('INVITE_EXPIRE_MINUTES', 10080);

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option controls the default authentication "guard" and password
    | reset options for your application. You may change these defaults
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | here which uses session storage and the Eloquent user provider.
    |
    | All authentication drivers have a user provider. This defines how the
    | users are actually retrieved out of your database or other storage
    | mechanisms used by this application to persist your user's data.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication drivers have a user provider. This defines how the
    | users are actually retrieved out of your database or other storage
    | mechanisms used by this application to persist your user's data.
    |
    | If you have multiple user tables or models you may configure multiple
    | sources which represent each model / table. These sources may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | You may specify multiple password reset configurations if you have more
    | than one user table or model in the application and you want to have
    | separate password reset settings based on the specific user types.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],

        // SCRUM-574: an account a super administrator created gets an emailed link to set its own password (the
        // invite) -- its own table, so it lasts days (INVITE_EXPIRE_MINUTES, above) and a password reset never replaces it. AcceptInviteController uses it. `php artisan auth:clear-resets invites` (scheduled
        // daily) removes expired ones.
        'invites' => [
            'provider' => 'users',
            'table' => 'account_invite_tokens',
            'expire' => $inviteExpireMinutes >= 60 ? $inviteExpireMinutes : 10080,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the amount of seconds before a password confirmation
    | times out and the user is prompted to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    | SCRUM-35: the password policy for every new password (sign-up, reset, change) -- at least `min` characters, with
    | letters and numbers, not containing the username or email, and (`uncompromised`) not in Have I Been Pwned's list
    | of breached passwords (only the first 5 characters of its SHA-1 hash are sent; if the service doesn't answer
    | within `uncompromised_timeout` seconds, the password is allowed).
    */
    'password_policy' => [
        'min' => (int) env('PASSWORD_MIN_LENGTH', 10),
        'uncompromised' => (bool) env('PASSWORD_CHECK_BREACHES', true),
        // At least 1: 0 would mean "wait for ever". To turn the check off, PASSWORD_CHECK_BREACHES=false.
        'uncompromised_timeout' => max(1, (int) env('PASSWORD_BREACH_CHECK_TIMEOUT', 3)),
    ],

    /*
    | SCRUM-34: two-factor sign-in with an authenticator app. `enabled` shows setting it up on the profile (sign-in asks
    | for the code whenever an account has it on, whatever this says); `window` is how many 30-second steps either side
    | a code may be off by. `admins_required_from` (SCRUM-34d, a date such as 2027-01-15, unset by default): platform
    | administrators without it see a reminder before that day and are sent to set it up from it (App\Support\
    | TwoFactorRequirement); nothing while `enabled` is off.
    */
    // SCRUM-427: how long a confirmed new email waits before it becomes the account's, when the current address is
    // verified -- its owner can stop it meanwhile ("This wasn't me"). Under 24 (or not a number) is 48: a misconfiguration
    // mustn't quietly gut it (security review). Over 72 is 48 too: the "This wasn't me" link lasts 4 days.
    'email_change_wait_hours' => ($emailChangeWait = (int) env('EMAIL_CHANGE_WAIT_HOURS', 48)) >= 24 && $emailChangeWait <= 72 ? $emailChangeWait : 48,
    // SCRUM-431: "This wasn't me" schedules a two-factor reset when two-factor was turned on this many days before the
    // change was asked for, or since (it may be an intruder's phone). 7-90; anything else (or not a number) is 14.
    'email_stop_two_factor_lookback_days' => ($lookback = (int) env('EMAIL_STOP_TWO_FACTOR_LOOKBACK_DAYS', 14)) >= 7 && $lookback <= 90 ? $lookback : 14,
    // SCRUM-433: "This wasn't me" on an account with no email puts its remembered address back only when it was
    // remembered at most this many days ago -- an old mailbox may belong to someone else now. 7-90; anything else is 30.
    'email_stop_restore_days' => ($restoreDays = (int) env('EMAIL_STOP_RESTORE_DAYS', 30)) >= 7 && $restoreDays <= 90 ? $restoreDays : 30,

    'two_factor' => [
        'enabled' => (bool) env('TWO_FACTOR_ENABLED', true),
        'admins_required_from' => env('TWO_FACTOR_ADMINS_REQUIRED_FROM'),
        // SCRUM-424: how long a reset by the team waits before it applies (hours). Under 1 (or not a number) is 48:
        // a mistyped value never removes the wait.
        'reset_wait_hours' => ($resetWait = (int) env('TWO_FACTOR_RESET_WAIT_HOURS', 48)) >= 1 ? $resetWait : 48,
        'recovery_codes' => 8,
        'window' => 1,
    ],

    // SCRUM-452 (Google sign-in, SCRUM-112): off until the sign-in and linking flows are in (SCRUM-454/455); while off,
    // its routes are a plain 404 (EnsureGoogleSignInIsEnabled).
    'google' => [
        'enabled' => (bool) env('GOOGLE_SIGN_IN_ENABLED', false),
    ],

];
