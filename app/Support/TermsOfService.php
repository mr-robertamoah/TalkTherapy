<?php

namespace App\Support;

use App\Models\TermsAcceptance;
use App\Models\User;
use Carbon\CarbonImmutable;

// SCRUM-586 (the user's decision, 2027-01-01): the one answer to "which Terms of service are current, and has this person
// agreed to them?" -- the version and its date from config/legal.php, acceptances in terms_acceptances. Sign-up records
// it (the required tick box); everyone else is asked once, on their next request (RequireTermsAcceptance).
final class TermsOfService
{
    // The sign-up forms' message when the tick box is left empty (Register, Google's "Finish setting up"), in the
    // visitor's language.
    public static function signUpMessages(): array
    {
        return ['terms.accepted' => __('auth_pages.terms_agreement.required')];
    }

    public static function version(): string
    {
        return (string) config('legal.terms_version');
    }

    // The date the current version took effect, YYYY-MM-DD.
    public static function effectiveOn(): string
    {
        return CarbonImmutable::parse((string) config('legal.terms_effective'))->toDateString();
    }

    public static function acceptedBy(User $user): bool
    {
        return $user->hasAcceptedTerms(self::version());
    }

    // Signed in and not yet agreed to the current version. False for nobody signed in.
    public static function pendingFor(?User $user): bool
    {
        return $user !== null && ! self::acceptedBy($user);
    }

    // Records that $user agreed to the current version, now. Once per version: agreeing again (two tabs, a double
    // click) keeps the first time.
    public static function record(User $user): void
    {
        $version = self::version();

        // Only a clash on the (user_id, version) unique key is passed over (createOrFirst) -- never any other error, as
        // INSERT IGNORE would. Not an upsert: its update branch would run into the table's append-only triggers.
        TermsAcceptance::query()->createOrFirst(
            ['user_id' => $user->id, 'version' => $version],
            ['accepted_at' => now()],
        );

        $user->rememberAcceptedTerms($version);
    }
}
