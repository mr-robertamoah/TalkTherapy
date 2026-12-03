<?php

namespace App\Support;

use Illuminate\Translation\Translator;

// SCRUM-486 (TT-9.3h groundwork, SCRUM-53): the server side of the safety/legal review gate. A `safety.*` line (or one
// in a `safety/...` group) is only served in a language reviewed for safety (Locales::isReviewed), and a `legal.*` one
// only in a language reviewed for legal -- anywhere else it comes out in English, as the frontend loader already does
// (resources/js/Support/localeMessages.js, SCRUM-480). Everything that translates on the server goes through get() --
// __(), trans(), trans_choice(), Lang::get()/choice(), @lang, mails and notifications (sent in the recipient's locale)
// -- so gating it here covers them all, the JSON lookup (lang/{locale}.json) included. has() / hasForLocale() say a
// gated key isn't there in that language.
//
// Fails closed: a language that isn't in config/locales.php, or whose flag is missing or anything but `true`, gets
// English. Bound over Laravel's translator in AppServiceProvider::register().
class ReviewGatedTranslator extends Translator
{
    // The gated groups; each is opened by its `{group}_reviewed` flag.
    private const GATES = ['safety', 'legal'];

    public function get($key, array $replace = [], $locale = null, $fallback = true)
    {
        $locale = $locale ?: $this->locale;

        return parent::get($key, $replace, $this->isGated($key, $locale) ? Locales::DEFAULT : $locale, $fallback);
    }

    // A gated key has no line in that language, whatever its files hold -- so nothing can decide on a line it would
    // never be shown (Locales::offer() picks the bar's `lang` with hasForLocale(), for instance).
    public function has($key, $locale = null, $fallback = true)
    {
        return ! $this->isGated($key, $locale ?: $this->locale) && parent::has($key, $locale, $fallback);
    }

    // trans_choice() / Lang::choice(): the plural rules follow the language the line is really in.
    protected function localeForChoice($key, $locale)
    {
        $locale = $locale ?: $this->locale;

        return $this->isGated($key, $locale) ? Locales::DEFAULT : parent::localeForChoice($key, $locale);
    }

    // Whether this key must be English in this language: a safety or legal line the language isn't reviewed for.
    // Public on purpose: the gate's own tests ask it directly, and so may anything that needs to know why a line is
    // English.
    public function isGated(string $key, ?string $locale): bool
    {
        if ($locale === Locales::DEFAULT) {
            return false;
        }

        // `safety.numbers.heading`, `safety/numbers.heading` and a package's `pkg::safety.x` alike.
        $group = explode('/', (string) $this->parseKey($key)[1], 2)[0];

        return in_array($group, self::GATES, true) && ($locale === null || ! Locales::isReviewed($locale, $group));
    }
}
