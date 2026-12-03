<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Lang;

// SCRUM-479 (TT-9.3a): the interface language -- which ones this deployment offers (config/locales.php), the
// person's choice (users.locale for an account, the tt_locale cookie for anyone), and the one their browser asks for,
// which is only ever suggested, never applied (the user's decision: English unless someone picks otherwise).
class Locales
{
    public const COOKIE = 'tt_locale';

    public const DEFAULT = 'en';

    // A year: a choice lasts until it's changed. Minutes.
    private const COOKIE_MINUTES = 60 * 24 * 365;

    /**
     * @return list<string>
     */
    public static function enabled(): array
    {
        return config('locales.enabled');
    }

    public static function isEnabled(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::enabled(), true);
    }

    /**
     * What the shared props (and later the switchers) list: the enabled ones, each named in itself, with the tag the
     * browser's Intl APIs format its dates and numbers with (SCRUM-481: resources/js/Support/format.js), and whether its
     * safety and legal wording has been reviewed -- the frontend loader keeps those lines English until then (SCRUM-480).
     *
     * @return list<array{code: string, label: string, intl: string, safetyReviewed: bool, legalReviewed: bool}>
     */
    public static function options(): array
    {
        return array_map(fn (string $code) => [
            'code' => $code,
            'label' => config("locales.supported.{$code}.label"),
            'intl' => self::htmlTag($code),
            'safetyReviewed' => self::isReviewed($code, 'safety'),
            'legalReviewed' => self::isReviewed($code, 'legal'),
        ], self::enabled());
    }

    // SCRUM-486: the one definition of "reviewed" for the safety / legal gates, server (ReviewGatedTranslator) and
    // browser (the flags options() shares) alike. Fails closed: only a `true` `{gate}_reviewed` flag on a supported
    // language counts -- an unknown language, a missing flag or anything else (`1`, `'yes'`) is unreviewed.
    public static function isReviewed(string $code, string $gate): bool
    {
        return config("locales.supported.{$code}.{$gate}_reviewed") === true;
    }

    // The person's choice: their account's, else this browser's cookie -- only ever an enabled one.
    public static function chosen(?User $user, Request $request): ?string
    {
        if ($user && self::isEnabled($user->locale)) {
            return $user->locale;
        }

        $cookie = $request->cookie(self::COOKIE);

        return self::isEnabled($cookie) ? $cookie : null;
    }

    // The browser's first language (by Accept-Language quality), when it's an enabled one other than English --
    // matched by the app's code or its Intl tag (a browser set to Twi sends `ak`), region ignored. Nothing when English
    // (or anything not on offer) ranks first: English first, as the user decided.
    public static function suggested(Request $request): ?string
    {
        // Symfony's getLanguages(): highest quality first, `fr_FR` style.
        $first = $request->getLanguages()[0] ?? null;
        if ($first === null) {
            return null;
        }

        $primary = strtolower(explode('_', str_replace('-', '_', $first))[0]);
        foreach (self::enabled() as $code) {
            if ($code !== self::DEFAULT && in_array($primary, [$code, config("locales.supported.{$code}.intl")], true)) {
                return $code;
            }
        }

        return null;
    }

    // SCRUM-485 (TT-9.3g): the one-time offer to switch to the browser's language, worded in that language (its lines
    // aren't loaded in the page, which only has the active locale's), with English where it has no line yet. Only when
    // there is a suggestion (SetLocale: nothing chosen, and the browser's first language is an enabled non-English
    // one); whether this device already answered (the tt_locale_offer cookie) is the page's check, so it isn't read
    // here. tt_locale_offer is client-only (set in the browser, not in EncryptCookies::$except): the server must never
    // decide anything on it.
    /**
     * @return array{locale: string, lang: string, label: string, question: string, switch: string, keep: string, failed: string}|null
     */
    public static function offer(?string $suggested): ?array
    {
        if (! self::isEnabled($suggested) || $suggested === self::DEFAULT) {
            return null;
        }

        $line = fn (string $key, array $replace = []) => __("common.locale.{$key}", $replace, $suggested);

        return [
            'locale' => $suggested,
            // The language the bar's text is really in: the suggested one's tag only once it has the offer's lines,
            // else English's (the fallback they're shown in until then).
            'lang' => self::htmlTag(Lang::hasForLocale('common.locale.offer.question', $suggested) ? $suggested : self::DEFAULT),
            'label' => $line('offer.label'),
            'question' => $line('offer.question', ['language' => config("locales.supported.{$suggested}.label")]),
            'switch' => $line('offer.switch'),
            'keep' => $line('offer.keep'),
            'failed' => $line('change_failed'),
        ];
    }

    // The tag for <html lang> and the browser's Intl APIs: the Intl tag where the app's code isn't one (Twi: `ak`).
    public static function htmlTag(string $locale): string
    {
        return config("locales.supported.{$locale}.intl") ?? $locale;
    }

    // This browser remembers the choice for a year (encrypted like every cookie, Lax, Secure as the session cookie is).
    public static function remember(string $locale): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, $locale, self::COOKIE_MINUTES, sameSite: 'lax'));
    }

    // Signing out ends this browser's choice too: on a shared device the next person starts in English, and nothing
    // about the last one (a language can say something about someone) carries into another account.
    public static function forget(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE));
    }

    // On registering or signing in: an account with no choice yet takes this browser's; otherwise the account's wins,
    // and this browser is set to it.
    public static function carryOver(User $user, Request $request): void
    {
        if ($user->locale === null) {
            $cookie = $request->cookie(self::COOKIE);

            if (self::isEnabled($cookie)) {
                $user->forceFill(['locale' => $cookie])->save();
            }

            return;
        }

        if (self::isEnabled($user->locale)) {
            self::remember($user->locale);
        }
    }
}
