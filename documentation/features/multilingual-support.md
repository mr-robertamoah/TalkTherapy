# Multilingual support (SCRUM-53, TT-9.3a–h)

> **Draft (SCRUM-486 groundwork).** Everything below the "Still owed before launch" heading must be done before Twi or
> French is switched on anywhere real. Until then the app is English-only by default, and the machinery described here
> is in place but invisible.

TalkTherapy's interface can be shown in more than one language: English (the default, always on), and -- once their
translations exist and have been checked -- Twi (Asante) and French. Choices, trade-offs and deferrals for each slice
are in `documentation/decision-log.md` (sections "SCRUM-53", "SCRUM-479" ... "SCRUM-487", "SCRUM-486 groundwork");
the per-slice hand-off for the display-language setting is `documentation/features/scrum-485-display-language.md`.

## What exists now

- **English is the default, always.** `ENABLED_LOCALES` (in `.env` / `.env.docker`) lists the languages a deployment
  offers; it defaults to `en`, and English is enabled whatever it says. Supported languages live in
  `config/locales.php` (`en`, `tw`, `fr`); an unknown code in `ENABLED_LOCALES` is ignored. The browser's own
  language is never applied by itself -- only suggested.
- **Display-language setting** (Profile, "Display language" card) for signed-in people -- kept on the account
  (`users.locale`) and in this browser (`tt_locale` cookie).
- **Guest switcher** in the footer for signed-out visitors (`tt_locale` cookie). Signing out forgets the cookie, so a
  shared device starts the next person in English.
- **One-time offer:** when nothing has been chosen and the browser's first language is an enabled non-English one, a
  bar under the navigation offers to switch (Switch / Keep English), worded in that language. Each device is asked
  once (`tt_locale_offer` cookie).
- **Page translation groups:** most text ships with the app (`lang/{locale}/*.php`, read by both PHP and Vue); the
  long Privacy text (`legal.*`) loads only with the Privacy page. Email wording (`mail.*`) and Laravel's own groups
  are server-only.
- **Dates and numbers** follow the language (`resources/js/Support/format.js`). English is formatted exactly as before.
  Twi is `tw` to the app but `ak` to the browser's Intl APIs; a browser whose Intl has no `ak` shows Twi pages' dates
  and numbers as Ghana's English (`en-GH`), never the browser's default.
- **Safety and legal wording stay English until reviewed.** `safety.*` (crisis help, emergency numbers, urgent-help
  ring and reports) and `legal.*` (Privacy) are only ever shown in a language whose `safety_reviewed` /
  `legal_reviewed` flag in `config/locales.php` is `true` -- a fluent counsellor reviews the safety wording, a lawyer
  the legal text. Until then those lines are English, on both sides:
  - in the browser, the translation loader drops them (SCRUM-480/487), and the page marks them `lang="en"`;
  - on the server (SCRUM-486), `App\Support\ReviewGatedTranslator` replaces Laravel's translator, so `__()`,
    `trans_choice()`, `Lang::get()`, `@lang`, and every mail and notification give the English line. It fails closed:
    an unknown language or a missing / non-`true` flag means English.
  - A Pest check (`TranslationKeysTest`) also refuses `lang/{code}/safety.php` / `legal.php` (or folders) for an
    enabled language not yet reviewed for them, so the reviewed files and the flag land together.
- **Account emails in the recipient's language.** The verify-email and password-reset emails (and every notification
  email, including the layout's "Hello!" / "Regards" / "trouble clicking the button" lines, now `mail.layout.*`) are
  written in the recipient's saved language when it's enabled, else English (`User::preferredLocale()`). Queued emails
  take the language when they are sent.

## Trying it out locally

1. Enable the languages for your local stack: add `ENABLED_LOCALES=en,tw,fr` to `.env.docker` (or `.env` outside
   Docker), then `docker compose up -d --force-recreate php queue` (run `php artisan config:clear` too if the config is
   cached). Remove the line again afterwards -- the default must stay `en`.
2. **There are no real Twi or French lines yet**, so the text stays English after switching. What changes:
   `<html lang>` (`ak` for Twi, `fr` for French), the `locale` Inertia prop, and date/number formatting (for example a
   date on the notification bell, or an amount like `GHS 50,00` in French).
3. **Setting:** log in as `locale_french_demo` / `password` (see Test data): pages are already French-tagged, because
   the account's saved language is `fr`. Open http://localhost:8000/profile -> "Display language" to change it.
4. **Guest switcher and offer:** see `documentation/features/scrum-485-display-language.md`, steps 3–4.
5. **Email language:** signed out, use "Forgot your password?" on the login page with
   `locale.french.demo@example.com`. Open Mailpit
   (http://localhost:8027): the email is sent in French -- which today means English text, since no French `mail.*`
   lines exist. With `ENABLED_LOCALES=en` the same account's emails are plainly English. The automated tests prove the
   real switch with test-only French lines (`tests/Feature/MultilingualGroundworkTest.php`).
6. **Safety gate:** nothing to see by hand until a translation exists; `tests/Feature/MultilingualGroundworkTest.php`
   shows a French `safety.*` line coming out English until `safety_reviewed` is `true`.

A successful result: with the three languages enabled, nothing breaks, every page still reads in English, the switcher
and setting list "English", "Twi", "Français", and switching changes the page's language tag and formatting only.

## Test data

Seeded by `LocaleDemoSeeder` (called from `DatabaseSeeder`; see `documentation/seeded-data.md`, "Accounts with a
non-English display language"):

| Username | Password | Saved language |
|---|---|---|
| `locale_twi_demo` | `password` | `tw` (Twi) |
| `locale_french_demo` | `password` | `fr` (French) |

Both only see their language when it is enabled. For "nothing chosen yet" (the one-time offer), use any other seeded
user without a saved language, for example `maria_garcia` / `password`. Add the two accounts to an existing local
database with `docker compose exec -u www-data php php artisan db:seed --class=LocaleDemoSeeder`.

## Automated checks

- `php artisan test tests/Feature/MultilingualGroundworkTest.php` -- the server-side safety/legal gate (`__`,
  `trans`, `Lang::get`, `trans_choice`, a `safety/` folder group, a notification mail; reviewed flags open it; fails
  closed), auth emails in an enabled saved language and English otherwise, the mail layout's English unchanged, and
  the seeded accounts.
- `php artisan test tests/Feature/TranslationKeysTest.php tests/Feature/LocaleFoundationTest.php
  tests/Feature/DisplayLanguageTest.php tests/Feature/GuestAuthStringsTest.php`.
- `npm run test:js` -- `tests/js/twiDateFallback.test.mjs` (Twi dates as `en-GH` where Intl lacks `ak`),
  `format.test.mjs`, `i18n.test.mjs`, `i18nRuntime.test.mjs` (the frontend gate), `localeOffer.test.mjs`,
  `rawTextLint.test.mjs`.

## Still owed before launch

TT-9.3h (SCRUM-486) stays open and **blocked on translations** until all of this is done:

1. **Twi and French files, checked by a fluent person:** `lang/tw/*.php` and `lang/fr/*.php` for the groups the
   earlier slices created (`common`, `guest`, `auth_pages`, `layout`, `ui`, `counsellors`, `requests`, `profile`,
   `mail`, ...). Placeholders (`:name`, `:count`) kept exactly; plurals in Laravel's `{1}...|[2,*]...` form. The
   wording queued "for the translation pass" in the decision log (SCRUM-483/484/485 "Kept as is" items) gets fixed in
   English at the same time.
2. **Safety and legal:** `safety.*` translated and reviewed by a fluent counsellor, `legal.*` by a lawyer, *before*
   either file is added -- then the file and `safety_reviewed` / `legal_reviewed: true` land in the same change.
   Without the review they stay English (both gates), which is the intended launch state if the review isn't done.
3. **Completeness check:** each fully translated group listed in that language's `complete` (`config/locales.php`), so
   `TranslationKeysTest` fails on any missing line or placeholder; partial groups fall back to English line by line.
4. **Enabling:** `ENABLED_LOCALES=en,tw,fr` in each environment's env file (not a code default), after the above.
5. **Playwright launch check:** with both languages enabled, drive the golden paths in Twi and French (guest switcher,
   one-time offer, profile setting, a counsellor card, the help-now dialog staying English, Privacy staying English,
   a password-reset email in Mailpit) per `.claude/workflows/playwright-qa.md`.
6. **Known gaps to decide on then:** month names in recognition labels are English (`F Y` on the server, `en-GB` in
   `RequestBadge`); the mail layout's footer ("All rights reserved.") comes from Laravel's own mail component, which
   isn't published, so it stays English unless a `lang/{locale}.json` line is added or the component published;
   admin pages are English-only (`lang="en"` root).
7. **Notifications' own English:** beyond the account emails, notifications are still written in English text, not
   keys. Six set a literal greeting that would stay English over a translated layout -- `->greeting('Hello!')` or
   `"Hello {$notifiable->name}!"` in `ConfirmNewEmailNotification`, `EmailChangedNotification`,
   `TwoFactorResetRequestedNotification`, `DataCopyDownloadedNotification`, `JournalExportedNotification` and
   `TherapyNotesExportedNotification` (`app/Notifications/`). Move them to `mail.*` keys (reusing `mail.layout.hello`
   where it fits) with the rest of each notification's lines.
