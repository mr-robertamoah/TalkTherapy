<?php

namespace App\Support;

use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\Session;
use App\Models\Therapy;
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

    // SCRUM-568 (M6): the line every email about a simulated refund carries.
    public const REFUND_NOTICE = 'Payments are simulated on this server, so this refund was simulated too: no money was taken, none was sent back, and nothing went to Paystack.';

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
