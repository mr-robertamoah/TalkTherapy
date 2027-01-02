<?php

namespace App\Support;

use App\Exceptions\PayoutException;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\Session;
use App\Models\Therapy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;
use RuntimeException;

// SCRUM-561 (TT-7.12): the one answer to "are payments simulated here?" -- the "payments off" switch for a testing
// server (PAYMENTS_SIMULATED, config('payments.simulated')). Every money path asks this, never the config directly.
//
// Allowed only when APP_ENV is exactly local, testing or staging AND neither Paystack key is a live one
// (sk_live_... / pk_live_...) -- an allow-list, so a production server named anything else ("prod", "Production", a typo) can never
// simulate (the user, 2026-12-27). Outside it isOn() is false, and AppServiceProvider refuses to boot with the switch
// configured on (assertAllowed()), so a misconfiguration fails loudly rather than charging nobody.
//
// A record is simulated when its is_simulated column says so, set once when it is made and never changed; the
// switch only decides what NEW records are. A therapy or group therapy started while it was on carries
// payments_simulated_at, and stays free after the switch goes off (appliesTo()).
class SimulatedPayments
{
    public const ALLOWED_ENVIRONMENTS = ['local', 'testing', 'staging'];

    // Every identifier a simulated record sends or receives instead of Paystack's (a reference, an authorization code,
    // a recipient code) carries this segment: at the start, or right after a prefix the app owns ("org_charge_sim_..."),
    // so prefix searches (ChargeOrganizationForModelAction::REFERENCE_PREFIX) keep matching. Paystack's own codes never
    // have it (their only underscore follows AUTH, RCP, TRF...), so the real client refuses any identifier that does.
    public const MARKER = 'sim_';

    // SCRUM-568 (M6): the line every email about a simulated refund carries. SCRUM-569 (review): only what it adds to
    // MAIL_NOTICE (which already says no money moved), so the email says that once.
    public const REFUND_NOTICE = 'This refund went through every step a real one does, but there is nothing to look for on a bank or card statement.';

    // SCRUM-569 (M7): the one label every email about a simulated record carries -- a subject prefix and a first line,
    // added by labelMail(). Each email may still say more about its own case (REFUND_NOTICE, "nothing needs following
    // up"...), but this is how a simulated email is recognised, in the inbox and in the body.
    public const MAIL_SUBJECT_PREFIX = '[Simulated] ';

    // SCRUM-621 (review): the sentence a notification-centre entry about a simulated record adds -- one copy for all.
    public const CENTER_NOTE = 'Payments are simulated on this server: no money moved.';

    public const MAIL_NOTICE = 'Simulated: payments are simulated on this server, so this is about a simulated record. No real money moved, and nothing was sent to Paystack.';

    // SCRUM-569 (M7, security review L3): the label's line on a security alert about a simulated payout destination --
    // after the warning, and saying the change itself is real.
    public const SECURITY_MAIL_NOTICE = 'Simulated: payments are simulated on this server, so no real money is paid to this destination. The change itself is real, so the warning above still applies.';

    // SCRUM-569 (M7): why ensureSwitchIs() refused a payout.
    public const SWITCH_CHANGED = 'Payments were switched between real and simulated since this page was loaded, so this payout was not started. Reload the page and check the balance again.';

    public static function isOn(): bool
    {
        $on = (bool) config('payments.simulated');

        return $on && self::problem(
            (string) app()->environment(),
            $on,
            config('services.paystack.secret_key'),
            config('services.paystack.public_key'),
        ) === null;
    }

    // SCRUM-569 (M7): whether an admin finance page shows its "Simulated" section -- while payments are simulated, or
    // once any of $candidates (queries for simulated rows, e.g. CounsellorPayout::query()->whereSimulated()) has a row,
    // so a testing server keeps showing what was made after the switch goes off. A real server has neither, so it never
    // shows the section (or works out its figures). Each candidate is an EXISTS that stops at its first row (and reads
    // the is_simulated index -- 2027_01_03_000001), tried in order until one answers.
    public static function adminSectionShown(Builder ...$candidates): bool
    {
        if (self::isOn()) {
            return true;
        }

        foreach ($candidates as $candidate) {
            if ($candidate->exists()) {
                return true;
            }
        }

        return false;
    }

    // SCRUM-569 (M7): refuses (409) a payout asked for from a page that showed the other kind of balance -- $shownSimulated
    // is what the page showed (the request's `simulated`), and a new payout is real or simulated by the switch. Called
    // before anything is claimed, so the payout made is always the kind the person saw.
    public static function ensureSwitchIs(bool $shownSimulated): void
    {
        if ($shownSimulated !== self::isOn()) {
            throw new PayoutException(self::SWITCH_CHANGED, 409);
        }
    }

    // Whether a payment for $payable is simulated: the switch is on now, or it was when the therapy or group therapy
    // started (its payments_simulated_at) -- a session follows its therapy or group. An organisation follows the
    // switch only; its billing periods (OrganizationInvoice.is_simulated) decide the rest where they apply.
    public static function appliesTo(Therapy|GroupTherapy|Session|Organization $payable): bool
    {
        if (self::isOn()) {
            return true;
        }

        $root = $payable instanceof Session ? $payable->for : $payable;

        return ($root instanceof Therapy || $root instanceof GroupTherapy) && ! is_null($root->payments_simulated_at);
    }

    // The boot guard (AppServiceProvider): throws when the switch is on where it isn't allowed. Pure, so it is tested
    // directly. The message names the problem, never the key.
    public static function assertAllowed(string $environment, bool $on, ?string $secretKey, ?string $publicKey = null): void
    {
        if ($problem = self::problem($environment, $on, $secretKey, $publicKey)) {
            throw new RuntimeException('PAYMENTS_SIMULATED is on, but '.$problem.' Turn it off (PAYMENTS_SIMULATED=false), '
                .'or fix the environment, then restart the app -- see "Simulated payments are off" in '
                .'documentation/operations/production-checklist.md for each host type.');
        }
    }

    // SCRUM-569 (M7): labels $mail as simulated when $simulated -- the subject prefix and MAIL_NOTICE as the first line
    // after the greeting -- and returns it. Called last in every money email's toMail(), so the label never depends on
    // the order the email built its lines in. A real email is returned unchanged.
    //
    // $securityNotice (security review L3): for a security alert, whose warning must come first and must not read as
    // ignorable -- the prefix is the same, but SECURITY_MAIL_NOTICE (the change itself is real) goes LAST instead.
    public static function labelMail(MailMessage $mail, bool $simulated, bool $securityNotice = false): MailMessage
    {
        if (! $simulated) {
            return $mail;
        }

        if (! str_starts_with((string) $mail->subject, self::MAIL_SUBJECT_PREFIX)) {
            $mail->subject(self::MAIL_SUBJECT_PREFIX.$mail->subject);
        }

        $notice = $securityNotice ? self::SECURITY_MAIL_NOTICE : self::MAIL_NOTICE;

        if (in_array($notice, $mail->introLines, true)) {
            return $mail;
        }

        if ($securityNotice) {
            $mail->introLines[] = $notice;
        } else {
            array_unshift($mail->introLines, $notice);
        }

        return $mail;
    }

    // A new simulated identifier: $prefix (the app's own, if it has one) then the marker then a UUID.
    public static function identifier(string $prefix = ''): string
    {
        return $prefix.self::MARKER.Str::uuid();
    }

    public static function isSimulatedIdentifier(int|string|null $value): bool
    {
        return is_string($value) && preg_match('/(^|_)'.preg_quote(self::MARKER, '/').'/', $value) === 1;
    }

    // Why the switch may not be on here, or null when it may (or is off).
    private static function problem(string $environment, bool $on, ?string $secretKey, ?string $publicKey): ?string
    {
        if (! $on) {
            return null;
        }

        if (! in_array($environment, self::ALLOWED_ENVIRONMENTS, true)) {
            return 'it is only allowed when APP_ENV is '.implode(', ', self::ALLOWED_ENVIRONMENTS).' (APP_ENV is "'.$environment.'").';
        }

        if (self::isLive($secretKey, 'sk_live_')) {
            return 'the Paystack secret key is a live key (sk_live_...). Simulated payments need test keys or none.';
        }

        if (self::isLive($publicKey, 'pk_live_')) {
            return 'the Paystack public key is a live key (pk_live_...). Simulated payments need test keys or none.';
        }

        return null;
    }

    private static function isLive(?string $key, string $prefix): bool
    {
        return ! is_null($key) && str_starts_with(strtolower(trim($key)), $prefix);
    }
}
