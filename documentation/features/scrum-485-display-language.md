# Display language, guest switcher and the one-time language offer (SCRUM-485, TT-9.3g)

Part 7 of 8 of multilingual support (SCRUM-53). Choices and deferrals are in the "SCRUM-485" section of
`documentation/decision-log.md`; the earlier slices' foundations (the `tt_locale` cookie, `users.locale`, `POST
/locale`, `suggestedLocale`) are in its SCRUM-53 / SCRUM-479–484 sections.

## What was built

- **"Display language" setting** on the profile page (`/profile`): a labelled drop-down of the enabled languages, each
  named in itself ("English", "Twi", "Français"), and a Save button. Saving keeps the choice on the account and in this
  browser (`POST /locale`) and reloads the page in that language -- no signing out, `<html lang>` updated.
- **Guest switcher** in the footer (signed-out visitors only): the same languages, "Language" + "Change", saved in this
  browser's `tt_locale` cookie.
- **One-time offer:** a slim white bar under the navigation (above the card on login / register) for a guest, or an
  account with no saved language, whose browser's first language is an enabled non-English one. It is written in that
  language (English until TT-9.3h adds the translations) and offers **Switch** or **Keep English**. Either answer is
  remembered in a `tt_locale_offer` cookie, so that device is never asked again (signing out doesn't clear it). Keep
  English saves nothing else. Never shown on the quick help chat (`/help/chat/{id}`) or the admin urgent-help queue.
- The profile page's strings (and the counsellor's edit dialogs, testimonials, guardianship, age verification...) moved
  to `lang/en/profile.php` / `lang/en/counsellors.php` (`edit`) with the English unchanged.

**Hidden by default:** while only English is enabled (`ENABLED_LOCALES` unset, today's default), the setting, the
footer switcher and the offer don't appear at all. They go live with TT-9.3h.

## Trying it out

1. Enable a second language for your local stack: add `ENABLED_LOCALES=en,fr` to `.env.docker`, then
   `docker compose up -d --force-recreate php` (the config reads it at boot; run `php artisan config:clear` too if the config is cached). There are no French lines yet, so pages
   stay in English text even after switching -- what changes is the page's language (`<html lang="fr">`, the
   `locale` prop, French date/number formatting). Remove the line again afterwards.
2. **Setting:** log in as a seeded user (see Test data), open http://localhost:8000/profile. A "Display language" card
   (after "Age Verification") lists English and Français. Choose Français and press Save: the page reloads; in DevTools
   `<html lang="fr">`. Log out and back in: still French (it's on the account). Choose English again to undo.
3. **Footer switcher:** log out (or use a private window). At the bottom of any page, beside the copyright, there is a
   "Language" drop-down with a Change button. Pick Français, press Change: the page reloads in French; the
   `tt_locale` cookie is `fr` (encrypted).
4. **Offer:** in a fresh private window, set the browser's preferred language to French first (Chrome: Settings ->
   Languages, move French to the top; Firefox: `intl.accept_languages` = `fr,en`). Open http://localhost:8000/about.
   A white bar under the navigation asks "Would you like to use TalkTherapy in Français?" with **Switch** and
   **Keep English**.
   - **Keep English:** the bar disappears and doesn't come back on any page, nor after reloading. Only a
     `tt_locale_offer=1` cookie was set -- no `tt_locale`, nothing on any account.
   - **Switch** (clear cookies first): the page reloads in French, and the bar is gone for good.
   - Log in as a user with no saved language while the browser is still French and the offer cookie cleared: the bar
     shows for them too. A user who saved a language (step 2) never sees it.
   - With the offer still unanswered, open a quick help chat (`/help/chat/{id}`): no bar there.
5. Keyboard: Tab reaches the drop-downs and buttons; screen readers announce "Display language" / "Language", each
   option in its own language, and the bar as a "Language suggestion" region.

## Test data

- Any seeded user without a saved language, e.g. `maria_garcia` / `password` (plain user) -- for the setting and the
  signed-in offer. See `documentation/seeded-data.md`.
- `sarah_johnson` / `password` (counsellor) -- her counsellor profile (`/counsellor/1`) shows the edit dialogs whose
  strings moved (contact, information, preferences with the languages-spoken picker, images, pricing, payout
  destination, and "create a licensing authority" in the verify form); their English should read exactly as before.
- No new seed data: the feature needs only `ENABLED_LOCALES` and a browser language. (Seeded `tw` / `fr` users come with
  TT-9.3h.)

## Automated checks

- `php artisan test tests/Feature/DisplayLanguageTest.php` -- the setting, the switcher, refusal of a disabled
  language, and when the offer prop is (and isn't) sent, worded in the suggested language.
- `npm run test:js` -- `tests/js/localeOffer.test.mjs` (every condition for showing the offer, and its cookie), the key
  checks (`i18n.test.mjs`) and the raw-text lint with the converted files enforced (`rawTextLint.test.mjs`).
