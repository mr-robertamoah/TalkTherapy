# Terms of service (SCRUM-586)

A Terms of service page at `/terms`, built like the privacy policy, and a record of who agreed to which version of it.

## What was built

- **The page** (`/terms`, `resources/js/Pages/Terms.vue`): readable by anyone -- signed out, signed in, a suspended
  account, or someone who hasn't agreed yet. An amber "not yet reviewed by a lawyer" notice, "Version 1, effective
  1 January 2027", an "On this page" list of anchors, and sections from "About these terms" to "Contact and disputes".
  The parts only a lawyer can fill in read "[To be completed after legal review: ...]" in grey italics. The numbers
  (verification months, platform fee, price hold, automatic end confirmation, closed-account erasure, minimum payouts)
  come from the server's settings. The organisation parts show only while organisations are switched on.
- **Footer links**: "Terms of service" beside Privacy in every footer (the full one, the sign-in pages', the suspended
  one and the admin area's), and in the account menu of a full-height chat page.
- **Sign-up**: the sign-up form and Google's "Finish setting up" have a required "I agree to the Terms of service and
  Privacy policy." tick box (both links open in a new tab). Without it the account isn't made; with it, the agreement is
  recorded with the current version and the time.
- **Everyone else is asked once**: someone signed in who hasn't agreed to the current version (an account from before
  this, one an administrator created, or anyone after a new version) is sent from any page to "We've published our
  Terms of service" (or "We've updated..." if they agreed to an earlier version). Ticking the box and "Agree and
  continue" records it and goes on to the page they were going to. Until then they can still read the terms and the
  privacy policy, sign out, open help and support and "Contact us", and use "I need help now". Someone who doesn't want
  to agree can download a copy of their data or close their account from the same page. A counsellor on call keeps
  answering urgent help (being rung, accepting, the chat).
- **"What we hold about you"** has a "Terms of service" section: each version agreed to and when. The downloaded copy of
  your data has it too (`summary.terms`).

Bumping the version (when the lawyer approves new text): `config/legal.php` -- see the production checklist.

## Test data

Local only (`DatabaseSeeder` -> `TermsOfServiceDemoSeeder`). Every other seeded account has already agreed. Password
`password`. See `documentation/seeded-data.md` ("Terms of service").

| Account | State |
|---|---|
| `terms_pending_demo` | Never agreed -- "We've published our Terms of service". |
| `terms_outdated_demo` | Agreed to an earlier version (`0-demo`) 30 days ago -- "We've updated our Terms of service". |

To add them to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=TermsOfServiceDemoSeeder`.

## How to try it

1. **The page, signed out.** Open http://localhost:8000/terms. You see the heading, "Version 1, effective 1 January
   2027.", the amber notice, the anchor list, and sections with grey "[To be completed after legal review: ...]" lines.
   "Payments and fees" states the platform fee (10% unless a super administrator changed it) and "held for 60 minutes";
   "Earnings and payouts" lists "GHS 50.00, USD 10.00". The footer has "Terms of service" beside "Privacy".
2. **Sign-up.** Sign out, open http://localhost:8000/register, fill in a username and password and press Register
   without ticking the box: the browser asks for it. (Sent anyway, the server answers "To create an account, tick the
   box to agree to the Terms of service and Privacy policy.") Tick it and register: you land on preferences, and
   "What we hold about you" (account menu) shows "You agreed to version 1 (the current one) on <today>."
3. **Asked once.** Sign in as `terms_pending_demo`. You land on "We've published our Terms of service". The header has
   only Help and support and Sign out; the footer Privacy, Terms of service, Help and support, Contact us. Try
   http://localhost:8000/therapies -- you come back to the question. "I need help now" still opens. Press "Agree and
   continue" without ticking: "Tick the box to agree...". Below, "Don't want to agree? Download a copy of your data"
   opens "What we hold about you", and "Delete Account" closes the account after the password. Tick the box and agree:
   you go on to the therapies page you tried.
4. **A new version.** Sign in as `terms_outdated_demo`: the page says "We've updated our Terms of service". Agree; "What
   we hold about you" then lists version 1 and version 0-demo.
5. **Suspended.** As `suspended_client_demo` (whole account suspended), open /terms: it shows
   with the suspended header and footer.

## Files

- `config/legal.php`, `app/Support/TermsOfService.php`, `app/Support/RestrictedAccountRoutes.php`, `app/Models/TermsAcceptance.php`, the migrations
  `2027_01_01_180000_create_terms_acceptances_table.php` and `2027_01_01_180001_add_append_only_triggers_to_terms_acceptances_table.php`.
- `app/Http/Middleware/RequireTermsAcceptance.php` (web and api, `bootstrap/app.php`).
- `app/Http/Controllers/TermsController.php`, `AcceptTermsController.php`; routes `terms`, `terms.accept.show`,
  `terms.accept.store`.
- `resources/js/Pages/Terms.vue`, `AcceptTerms.vue`, `Components/TermsAgreementCheckbox.vue`; `lang/en/legal.php`
  (`legal.terms.*`), `lang/en/auth_pages.php` (`terms_agreement`, `accept_terms`).
- Tests: `tests/Feature/TermsOfServiceTest.php`, `tests/js/termsOfService.test.mjs`.
