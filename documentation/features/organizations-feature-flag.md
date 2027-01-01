# Organisations behind one switch (SCRUM-600)

## What was built

Every organisation feature now sits behind one server setting, `ORGANIZATIONS_ENABLED`
(`config/organization.php` -> `organization.enabled`). It is **off when unset**, so a test or production server shows no
organisations until it is set. The env templates (`.env.example`, `.env.docker.example`) leave it commented out, because
servers are built from them; for local development set `ORGANIZATIONS_ENABLED=true` in your `.env.docker`
(CONTRIBUTING.md). The test suite (`phpunit.xml`, `phpunit.mysql.xml`) turns it on.

One helper answers "are organisations on?": `App\Support\OrganizationsFeature` (`enabled()`, `revenueShareEnabled()`,
`requestTypes()`, `hides()`, `skipped()`, `NOTIFICATIONS`). Nothing else reads the config. The frontend reads one shared
prop, `features.organizations` (`HandleInertiaRequestsV2`).

`PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` is now a sub-flag: it only applies while `ORGANIZATIONS_ENABLED` is on
(`OrganizationsFeature::revenueShareEnabled()`, used by the `org_revenue_share` middleware, the earnings split, payouts,
payout accounts and "Practises with").

### With the switch off

- **Routes:** every organisation route is a plain 404 (route middleware `organizations`,
  `EnsureOrganizationsAreEnabled`) -- organisation pages and their JSON, "My organizations", creating and applying,
  members, counsellors, admins, join links' admin page, compensation terms (including
  `requests.compensation_counter_offer`), reconciliation and exports, payment instrument, payout account, payouts,
  revenue, and the admin pages (Organisations, an organisation's page, Organisation billing, settlement retry, lifting a
  billing suspension, organisation payout review and payouts). `OrganizationRouteMiddlewareCoverageTest` fails if a new
  organisation route is added without the middleware.
- **No organisation UI:** no "My organizations" link in the nav; no Organisations or Organisation billing items in the
  admin sidebar, no badges for them, no organisation verification in the "Requests to resolve" queue or the overview's
  to-do list, no organisation totals or money rows on the admin overview (left out by the server), no "Organisation" filter on Admin > People >
  Counsellors; no "Paid by ..." on therapy and group cards, no "covered by your organisation's plan" on a therapy, no
  "Practises with ..." on a counsellor's profile or payment section; no "Organisation pay changes" notification choice;
  no "What are organisations?" help entry.
- **Requests and links:** organisation requests (verification, counsellor and member invites and applications,
  compensation changes) are left out of everyone's Requests list and count, and answering one says "Request was not
  found." Opening an organisation join link says the link was not found; making one is refused (404); they aren't
  listed.
- **Payments -- members pay as individuals from their next session or payment.** No retainer covers anyone
  (`GetRetainerCoveringOrganizationAction` returns nothing), so a strictly gated paid therapy asks the member to pay;
  paying "through my organisation" is refused. A member's own checkout waits ("Your organisation's payment for this is
  still being processed...") while a charge to their organisation's card for the same thing is still pending, for at
  most `ORG_STALE_CHARGE_ALERT_AFTER_HOURS` (24 by default).
- **No organisation invoice line is written while off.** A session that started under cover before the switch-off and
  is held after it is billed to no one (an accepted loss; the production checklist has SQL to find such sessions for
  billing by hand). And a member who paid for something themselves (a successful payment, or an access grant a refund
  hasn't undone, for the session or for the therapy when it is paid per therapy) is never billed to the organisation
  for it, so nothing is billed twice once the switch is back on.
- **Invoices are paused, not cancelled.** The organisation scheduled jobs are logged no-ops (log line "Organisations
  are switched off on this server (ORGANIZATIONS_ENABLED) -- skipped." with the job's name):
  `settle-due-organization-invoices`, `compensation-request-expiry-reminders`, `expire-stale-compensation-requests`.
  An open invoice stays open and is settled on the first run after the switch goes back on (several months at once
  after a long pause). `reconcile-stale-org-charges` **keeps running**: it only records the outcome of charges already
  in flight, as the Paystack webhook does.
- **Notifications:** no organisation notification is sent on any channel (`SuppressOrganizationNotifications`, for every
  class in `OrganizationsFeature::NOTIFICATIONS`), and ones already in a person's notification list are hidden until the
  switch is back on. Two are still sent, because they are about money already moved
  (`OrganizationsFeature::SENT_EVEN_WHILE_OFF`): an organisation-financed payment refunded, and an organisation payout's
  outcome (while off, with no link to the organisation's dashboard).
- **Nothing is deleted.** Organisations, memberships, affiliations, invoices, requests, links and notifications all
  stay. Past payments and earnings keep their "paid by your organisation" / organisation-share labels (history).

### Switching it back on

Everything resumes: the routes answer, coverage applies again from the next session or payment, open invoices are
settled by the next daily run, hidden requests, links and notifications come back.

## How to try it

### Test data

Use the local seed (`documentation/seeded-data.md`, section "Organization admin dashboard (SCRUM-165)"); every account's
password is `password`:

- `org_demo_admin` -- owns "Org Demo Wellness Collective" (id 1 in a fresh seed).
- `org_demo_member` -- an active member on a retainer, with "Org Retainer Demo Therapy (Per Therapy)" showing "Paid by"
  and the organisation's cover.
- `org_demo_member_invitee` -- has a pending organisation member invitation in Requests.
- `suspension_demo_normal_admin` -- a normal (not super) platform administrator (admin sidebar, badges,
  overview). Never use the real super administrator account for QA.

### With organisations on (the local default)

Make sure `.env.docker` has `ORGANIZATIONS_ENABLED=true` (add it if missing -- the example leaves it commented out),
then recreate the containers: `docker compose up -d --force-recreate php queue`.

1. Sign in as `org_demo_admin`: the nav has "My organizations"; `/organizations/1/dashboard` opens.
2. Sign in as `org_demo_member`: the retainer therapy's card says "Paid by Org Demo Wellness Collective".
3. Sign in as `suspension_demo_normal_admin`, open `/administrator`: the sidebar has Organisations and Organisation billing.

### With organisations off

1. Set `ORGANIZATIONS_ENABLED=false` in `.env.docker` and run
   `docker compose up -d --force-recreate php queue` (the queue container runs the scheduler and the workers).
2. As `org_demo_admin`: no "My organizations" link; `/organizations/mine/dashboard` and `/organizations/1/dashboard`
   are a 404 page.
3. As `org_demo_member`: the retainer therapy's card has no "Paid by", and its payment details no longer say it is
   covered by the organisation's plan -- the usual way to pay is offered instead (the member pays as an individual).
4. As `org_demo_member_invitee`: the Requests menu no longer lists the organisation's invitation.
5. As `suspension_demo_normal_admin` at `/administrator`: no Organisations or Organisation billing in the sidebar, no organisation
   figures on the overview; `/administrator/organizations` is a 404.
6. Run the settlement by hand: `docker compose exec -u www-data php php artisan schedule:test --name=settle-due-organization-invoices`
   and look for the "skipped" line in `storage/logs/laravel-*.log`; the billing-suspended demo invoice is still `open`
   or `failed` as before.
7. Set it back to `true`, recreate the containers: everything above is back, nothing was lost.

A successful result: with the switch off nothing on any page mentions organisations (apart from past payment history
and general prose such as the privacy page), every organisation URL is a 404, and switching back restores it all.

## Tests

- `tests/Feature/OrganizationsFeatureOffTest.php` -- the flag's default, every organisation route a 404 (as an
  administrator), pages reopening when switched back on, the shared prop and notification choices, the admin area,
  real organisation pages on then off, retainer members paying as individuals, no organisation charge, a session held
  while off billed to no one, no line for a member who paid or was granted access (per session and per therapy, and
  after switching back on) unless that payment is no longer successful, a pending organisation charge still resolved
  while off, a member's checkout waiting on one until the stale threshold, settlement paused then resumed, each paused
  job a logged no-op, notifications stopped and hidden (the two money ones still sent, the payout email with no
  dashboard link), requests hidden and unanswerable, join links refused, no "Practises with".
- `tests/Feature/OrganizationRouteMiddlewareCoverageTest.php` -- the ratchet: every organisation route (by name, path or
  controller) carries `organizations`; every `org_revenue_share` route does too.
- The rest of the suite runs with the switch on (`phpunit.xml`), unchanged.
