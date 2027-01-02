# Seeded Test Data

> **Only on local and testing (SCRUM-429):** every seeder refuses to run when `APP_ENV` is anything else (these accounts
> have known passwords and published two-factor keys), unless `ALLOW_DEMO_SEED=true` is given as a one-off on the
> command line. The Docker entrypoint never seeds production either.
>
> **On a server (the test server and production, SCRUM-572)** nothing here exists: the only setup is
> `php artisan talktherapy:bootstrap`, which creates the first super administrator (credentials chosen by whoever runs
> it) and the reference data below. See "Setting up a new server" in `documentation/operations/production-checklist.md`.

Reference for what's in the local database after seeding, so you can log in and exercise features
through the UI without creating accounts by hand. Regenerate at any time with:

```bash
docker exec talktherapy-php php artisan migrate:fresh --seed
```

This drops and recreates all tables, then runs `database/seeders/DatabaseSeeder.php`. It's
destructive to whatever is currently in the local DB — fine for dev, don't run it against
anything you care about keeping.

## Logging in

The login page (`/login`) has a "Login with username" checkbox that toggles between an email
field and a username field — either works with the same password for every seeded account below.

## Super Admin

| Field | Value |
|---|---|
| Username | `mr_robertamoah` |
| Email | `mr_robertamoah@yahoo.com` |
| Password | value of `SUPER_PASSWORD` in your `.env.docker` |
| Date of birth | 40 years ago (an adult: since SCRUM-589 administrators follow the guardian rules when they take part as clients) |

Has an `Administrator` record with `type = super` — use this account for `/administrator` and
anything admin-gated.

## Reference data

Languages (10), religions (8), therapy cases (12), professions (10) and licensing authorities (5), recorded as added by
the super admin. The lists live in `database/seeders/ReferenceDataSeeder.php` (SCRUM-572), the one source shared by the
local seed and the server bootstrap (`php artisan talktherapy:bootstrap`). Some demo seeders add a few more rows of
their own (e.g. a licensing authority for "Your Data").

## Demo users

All seeded demo users share the password **`password`**. Email is already verified
(`email_verified_at` set) for every one of them, so none of the email-verification flow blocks
login — if you specifically need to test *that* flow, register a fresh account instead (see
"Testing the registration/verification flow" below).

The first 6 are also **counsellors** (verified, with a profile, languages, cases, and religion
already attached); the last 4 are plain users.

| # | Username | Email | Name | Counsellor? |
|---|---|---|---|---|
| 1 | `sarah_johnson` | sarah.johnson@example.com | Sarah Johnson | Yes — Dr. Sarah Johnson (#1) |
| 2 | `michael_chen` | michael.chen@example.com | Michael Chen | Yes — Dr. Michael Chen (#2) |
| 3 | `emma_williams` | emma.williams@example.com | Emma Williams | Yes — Dr. Emma Williams (#3) |
| 4 | `david_brown` | david.brown@example.com | David Brown | Yes — Dr. David Brown (#4) |
| 5 | `lisa_anderson` | lisa.anderson@example.com | Lisa Anderson | Yes — Dr. Lisa Anderson (#5) |
| 6 | `james_wilson` | james.wilson@example.com | James Wilson | Yes — Dr. James Wilson (#6) |
| 7 | `maria_garcia` | maria.garcia@example.com | Maria Garcia | No |
| 8 | `john_davis` | john.davis@example.com | John Davis | No |
| 9 | `amy_taylor` | amy.taylor@example.com | Amy Taylor | No |
| 10 | `robert_miller` | robert.miller@example.com | Robert Miller | No |

A counsellor logs in with the same account as the underlying user (there's no separate
counsellor login) — e.g. log in as `sarah_johnson` / `password` to act as Dr. Sarah Johnson.

## Reference data

Seeded once, shared across all users: 10 languages, 8 religions, 12 therapy cases (Anxiety,
Depression, Trauma/PTSD, etc.), 10 professions, 5 licensing authorities.

## Sample content (regenerated randomly on every reseed — IDs below are illustrative)

After a fresh seed you'll get roughly:
- **5 therapies**, owned by the 4 non-counsellor users, each assigned a random counsellor from
  the 6 above, with 2-4 topics and 2-5 sessions each (mixed `pending`/`held`/`in_session`/
  `abandoned` status) — some `anonymous`, some `public`, randomly, so you can find both cases to
  test against.
- **3-5 group therapies**, each with 3-8 participating users and 1-3 counsellors.
- **3-6 discussions** between counsellors, tied to a random therapy.
- **~20 posts** from counsellors (mental-health articles) plus a few from regular users, with
  likes and comments from other seeded users.

Additionally, three **named, deterministic** records exist on every reseed specifically for
exercising the dedicated chat pages (see `documentation/features/scrum-20-live-chat.md`): a
`Chat Demo Individual Therapy` and `Chat Demo Group Therapy` (both `IN_SESSION` with a live
session, client `maria_garcia` / counsellor `sarah_johnson`), and a `Chat Demo Discussion`
(`IN_SESSION`, between `sarah_johnson` and `michael_chen`, with existing messages).
`Chat Demo Individual Therapy` also has two cases and two topics (`Chat Demo Topic: Sleep`, `Chat Demo Topic: Work
stress`), so the session and topic forms' pickers have something to show (SCRUM-508, see
`documentation/features/picker-everywhere.md`).
An `Editable Demo Discussion` (`PENDING`, three days out at 10:00–10:40, owned by `sarah_johnson`
with `michael_chen`, on the `Chat Demo Individual Therapy`) is there for trying the update-discussion
form (SCRUM-379).

**Chat session picker and topic filter (SCRUM-613):** `ChatFilterDemoSeeder` adds `Chat Filter Demo Therapy`
(`maria_garcia` with `sarah_johnson`, free, private, **no session running**), so its chat page
(`/therapies/{id}/chat`) shows the session picker. Its sessions, newest first: `Chat Filter Demo: Missed session`
(failed, yesterday, no messages), `Chat Filter Demo: In-person session` (held, in person, 3 days ago),
`Chat Filter Demo: Second session` (held, online, 7 days ago, 6 messages, 3 about `Chat Filter Demo Topic: Sleep`) and
`Chat Filter Demo: First session` (held, online, 14 days ago, 5 messages: 2 about Sleep, 1 about
`Chat Filter Demo Topic: Work`). The chat opens on the Second session; choosing "Chat Filter Demo Topic: Sleep" in the
topic filter shows its 5 messages from both sessions. It is made only if missing, so it is safe to re-run
(`db:seed --class=ChatFilterDemoSeeder`). For a counsellor's topic actions during a live session (set as current, then
send), use `Chat Demo Individual Therapy` as `sarah_johnson` (after `demo:refresh-chat` if its hour has passed).

**Notification bell (SCRUM-39):** `NotificationCenterSeeder` gives `maria_garcia` 19 notifications, some unread
and more than one page. It gives `sarah_johnson` 1 on her account and 3 on her counsellor profile, labelled
"As counsellor". They link to the Chat Demo therapy, group and discussion. It is safe to re-run on an existing
database (`db:seed --class=NotificationCenterSeeder`). See `documentation/features/scrum-39c-notification-bell.md`.
The demo sessions and the demo discussion are live for **one hour after seeding**. After that their end time has passed, and the chat pages have nothing to send into. To make them live again without reseeding, run `docker compose exec php php artisan demo:refresh-chat`.

`Chat Demo Group Therapy`'s live session has **two** active counsellors (`sarah_johnson` and
`michael_chen`) specifically so cross-counsellor session-notes isolation (see
`documentation/features/scrum-21-session-notes.md`) is browser-verifiable, not just Pest-covered:
log in as either counsellor on `/group-therapies/{id}/chat` and confirm you never see the other's
private notes.

`Chat Demo Group Therapy` is also the fixture for anonymity masking (see
`documentation/features/scrum-71-anonymity-masking.md`): the group itself is **not** anonymous,
but `john_davis` is attached as a member with a per-member `anonymous = true` pivot row, and has
an existing message in the group's live session — log in as anyone else in the group
(`maria_garcia` or `sarah_johnson`) to see that message's sender masked, or as `john_davis` to see
it show their own real identity.

A fourth named, deterministic record exists for the group-therapy membership/join flow (see
`documentation/features/scrum-72-group-therapy-membership.md`): `Membership Request Demo Group
Therapy`, created by `maria_garcia` with `allow_anyone = false`, with a **PENDING** membership
request already sent by `amy_taylor`. Log in as `maria_garcia` to see and accept/reject the
pending request, or as `amy_taylor` to see your own request still pending.

Query the actual current values anytime rather than trusting numbers to stay the same across
reseeds:

```bash
docker exec talktherapy-php php artisan tinker --execute="
foreach (\App\Models\Therapy::with('addedby','counsellor')->get() as \$t) {
    echo \$t->id.' | '.\$t->name.' | owner='.\$t->addedby->username.' | counsellor='.\$t->counsellor->name.PHP_EOL;
}"
```

## Counsellor verification request (SCRUM-301)

| Username | Password | Purpose |
|---|---|---|
| `unverified_counsellor` | `password` | Dr. Unverified Counsellor — not yet verified, with a verified email, a phone and an adult date of birth. Their counsellor settings page (`/counsellor/{id}/settings`, Verification section -- SCRUM-522) shows "request verification", which needs a licensing authority, the licence number, a copy of the licence, and a national ID number or scan. |

## Counsellor account deletion (SCRUM-134)

Two dedicated accounts, kept separate from the 6 main demo counsellors above since those are
woven into therapies/group therapies/discussions/chat demo data used by many other features:

| Username | Password | Purpose |
|---|---|---|
| `deletable_counsellor` | `password` | Dr. Deletable Counsellor — no pending sessions, therapies, or affiliations. Log in and open Counsellor Settings (`/counsellor/{id}/settings`, Account section -- SCRUM-522) to delete the account; it should succeed. |
| `blocked_counsellor` | `password` | Dr. Blocked Counsellor — has an in-session therapy (`Counsellor Deletion Demo Therapy`, client: `blocked_counsellor_client`). Deletion should be rejected by `EnsureCanDeleteCounsellorAction`'s eligibility gate. |

Log in as `mr_robertamoah` (the super admin) and visit `/administrator` → counsellors to test
admin-triggered deletion of either account instead.

## Payment UI (SCRUM-157/158)

Dedicated accounts and therapies for testing the Pay Now flow, since the random demo therapies
above only *might* land on `PAID` and never deterministically pair the two payment models
(`PER_THERAPY`/`PER_SESSION`) with a specific client/counsellor:

| Username | Password | Purpose |
|---|---|---|
| `payment_demo_client` | `password` | Owns both payment demo therapies below. |
| `payment_demo_counsellor` | `password` | Assigned counsellor on both — log in as this account to confirm no Pay control ever renders for a counsellor. |

| Therapy | Payment model | Notes |
|---|---|---|
| Payment Demo Therapy (Per Therapy) | `PER_THERAPY`, USD 150 | Pay Now lives on the "payment details" tab. |
| Payment Demo Therapy (Per Session) | `PER_SESSION`, USD 50 | Has one seeded session ("Payment Demo Session"), always within 5 minutes of its start time so it's immediately the therapy's active session — Pay Now lives in the "Session Actions" modal (double-click the expanded active-session panel to open it). |

## Refund request UI (SCRUM-250)

Dedicated accounts and already-**SUCCESS**-paid therapies for testing the client refund-request
control (the payment demo data above is deliberately left unpaid, to test the Pay Now flow
itself):

| Username | Password | Purpose |
|---|---|---|
| `refund_demo_client` | `password` | Owns all five refund demo therapies below. |
| `refund_demo_counsellor` | `password` | Assigned counsellor on all five — log in as this account to confirm no "request a refund" control ever renders for a counsellor, and to see the "Refunded" payment-status label (SCRUM-253). |

| Therapy | Payment model | Notes |
|---|---|---|
| Refund Demo Therapy (Per Therapy) | `PER_THERAPY`, USD 120, transaction already `SUCCESS` | "request a refund" lives on the "payment details" tab, right below the "Paid" label. |
| Refund Demo Therapy (Per Session) | `PER_SESSION`, USD 40, transaction already `SUCCESS` | Has one seeded session ("Refund Demo Session"), within 5 minutes of its start time *at seed time* so it's immediately the therapy's active session (it fails once its window passes -- reseed to get it back) — "request a refund" lives in the "Session Actions" modal. |
| Refund Demo Therapy (Pending Admin Review) | `PER_THERAPY`, USD 80, transaction already `SUCCESS` | Already has a `PENDING` refund request on it (SCRUM-251) — visit `/administrator/refund-requests` as the super admin to see and act on it immediately, with no manual "ask" step needed first. |
| Refund Demo Therapy (Refunded) | `PER_THERAPY`, USD 100, transaction already `SUCCESS` | Already has a `SUCCESS` `Refund` row on it (SCRUM-253) — the "payment details" tab shows "Refunded" (not "Paid") for both `refund_demo_client` and `refund_demo_counsellor`, and no "request a refund" control renders for either. |
| Refund Demo Therapy (Public) | `PER_THERAPY`, USD 50, transaction already `SUCCESS`, **public** | SCRUM-368: the "payment details" tab shows "Paid" to `refund_demo_client`, `refund_demo_counsellor` and admins; any other signed-in account browsing it sees no payment status. |

## Group therapy per-member payment (SCRUM-259, TT-7.4d)

Dedicated accounts and PAID group therapies for testing per-member payment/refund/roster
behavior, since the random demo group therapies never deterministically produce a PAID group with
a known payment split across members:

| Username | Password | Purpose |
|---|---|---|
| `group_payment_demo_member_paid` | `password` | Already has a `SUCCESS` transaction on both groups below. |
| `group_payment_demo_member_unpaid` | `password` | Has never paid on either group. |
| `group_payment_demo_counsellor` | `password` | Assigned counsellor on both groups — log in as this account to see the per-member payment roster (SCRUM-261). |

| Group Therapy | Payment model | Notes |
|---|---|---|
| Group Payment Demo (Per Therapy) | `PER_THERAPY`, USD 100 | "payment details" tab shows `group_payment_demo_member_paid` as "Paid" and `group_payment_demo_member_unpaid` with a real "pay now" control -- each scoped to their own status, not each other's. |
| Group Payment Demo (Per Session) | `PER_SESSION`, USD 50 | Has one seeded session ("Group Payment Demo Session"), always within 5 minutes of its start time so it's immediately the group's active session -- same per-member split, in the "Session Actions" modal. |

## Group therapy strict payment gate / late-joiner (SCRUM-270, TT-7.5b)

A dedicated, deterministic strict-gated GroupTherapy for testing the payment-required
redirect/banner and the late-joiner "free historical access" exemption -- the group above
(SCRUM-259) is PAID but trust-based (`strictPaymentGate: false`), so it never blocks access on
its own.

| Username | Password | Purpose |
|---|---|---|
| `group_strict_gate_demo_counsellor` | `password` | Active counsellor on the group below -- log in as this account to confirm a counsellor is never gated, and to toggle the payment-gate settings on the "payment details" tab (SCRUM-269). |
| `group_strict_gate_demo_member_unpaid` | `password` | Joined at group creation, never paid -- visiting the group's page redirects to Home with the payment-required banner (SCRUM-266). |
| `group_strict_gate_demo_late_joiner` | `password` | Joined 5 days ago (well after the group and its "before" session below), never paid -- can still open the "Group Strict Gate Demo Session (Before Late Joiner)" session's chat for free, but is blocked from "...( After Late Joiner)" the same way `member_unpaid` is blocked from everything (SCRUM-267). |

| Group Therapy | Payment model | Notes |
|---|---|---|
| Group Strict Payment Gate Demo | `PER_THERAPY`, USD 100, `strictPaymentGate: true`, `allowFreeHistoricalAccess: true` | Two seeded sessions, one dated 20 days ago (before the late joiner's own join) and one dated yesterday (after it) -- log in as `group_strict_gate_demo_late_joiner` and compare access to each to see the late-joiner exemption directly. |

## Counsellor payout (SCRUM-228)

A dedicated counsellor with pending earnings but no payout destination yet, for testing the
onboarding-then-withdraw golden path on the counsellor settings page's "Payouts" section, since none of
the demo data above deterministically produces a `CounsellorEarning` row to withdraw:

| Username | Password | Purpose |
|---|---|---|
| `payout_demo_client` | `password` | Owns the two seeded therapies whose transactions back the earnings below. |
| `payout_demo_counsellor` | `password` | Dr. Payout DemoCounsellor — has two pending `CounsellorEarning` rows in GHS (net GHS 81.00 + GHS 54.00 = GHS 135.00 total), above the seeded GHS minimum payout threshold, but no `CounsellorPayoutAccount` yet. Log in and open Counsellor Settings (`/counsellor/{id}/settings#payouts`, SCRUM-522) to see the Payouts section, onboard a bank/mobile-money destination, and (once a real `PAYSTACK_SECRET_KEY` is configured in `.env.docker` — see `documentation/features/scrum-110-paystack-payments.md`) trigger a withdrawal. |

## Organization admin dashboard (SCRUM-165)

A deterministic org (both provider and consumer) exercising every section of the org-admin
dashboard, since the random demo data has no organizations at all:

| Username | Password | Purpose |
|---|---|---|
| `org_demo_admin` | `password` | Owns "Org Demo Wellness Collective" (id 1 in a fresh seed) as its owner-role admin. Log in and visit `/organizations/{id}/dashboard`. Also has a payment method already on file (masked `**** 4242`, GHS) — visit `/organizations/1/payment-instrument` (SCRUM-240) to see the "current payment method" state; registering/replacing one for real needs a live Paystack checkout round trip, not completable in this dev environment (no `PAYSTACK_SECRET_KEY` configured). |
| `org_demo_plain_admin` | `password` | A second, plain (non-owner) admin of the same org — log in as this account to see the read-only admin list (no add/promote/demote/remove controls), or log in as `org_demo_admin` to promote/demote/remove this account and exercise the last-owner-protection error (SCRUM-166). |
| `org_demo_counsellor` | `password` | Dr. Org DemoCounsellor — already ACTIVE-affiliated with the org, with agreed compensation (USD 2,000.00 fixed), PLUS a pending compensation-change negotiation (org proposing USD 2,500.00) awaiting their decision — log in and visit `/organizations/mine/dashboard` to accept/reject/counter-offer it (SCRUM-167). |
| `org_demo_applicant` | `password` | Dr. Org DemoApplicant — has a pending `ORGANIZATION_COUNSELLOR_APPLICATION_REQUEST` to the org (no affiliation row yet — distinct from the already-affiliated counsellor above, per AC7's "pending Request vs. pending affiliation" distinction). |
| `org_demo_member` | `password` | Org DemoMember — already ACTIVE member with a retainer billing config (one-to-one therapy only, SCRUM-616). Log in and visit `/organizations/mine/dashboard` to see it under "My Memberships" (SCRUM-168). Also owns two PAID therapies with `org_demo_counsellor` ("Org Retainer Demo Therapy (Per Therapy/Per Session)", with an immediately-active session on the latter) exercising the client-facing org-billing disclosure that replaces the Pay control (SCRUM-242) — visit `/therapies/{id}`'s "payment details" tab, or the per-session therapy's session-actions modal. Both therapies' cards and "details" tab show the "Sponsored" badge (SCRUM-180, retainer cover) -- to them only. |
| `org_demo_member_applicant` | `password` | Org DemoMemberApplicant — has a pending `ORGANIZATION_MEMBER_APPLICATION_REQUEST` to the org (no membership row yet, same distinction as above). |
| `org_demo_member_invitee` | `password` | Org DemoMemberInvitee — has a pending `ORGANIZATION_MEMBER_INVITE_REQUEST` (org-initiated, no membership row yet) — accept it via the account dropdown's "Requests" menu to exercise SCRUM-168's AC2. |
| `org_demo_payperuse_member` | `password` | Org DemoPayPerUseMember — active member on PAY_PER_USE billing, with one fully-resolved financed Therapy (Transaction success, `CounsellorEarning` paid out) — log in as `org_demo_admin` and visit `/organizations/1/reconciliation` (SCRUM-241) to see this row in the "Financed Sessions" table. Their own "Org Pay-Per-Use Demo Therapy" shows the "Sponsored" badge (SCRUM-180, a charge to the organisation's card). They are also a member of "Org Pay-Per-Use Demo Group" (PAID, per therapy, USD 30, made and run by `org_demo_counsellor`, accepts organisation-sponsored members), paid for by the org's card at the group's listed price (SCRUM-420/595): a "Group therapy" row on the reconciliation page, USD 30.00 (counsellor 27.00, fee 3.00), and a "Sponsored" badge on the group for them. And they are an unpaid member of "Org Sponsored Demo Group" (SCRUM-595, below), whose page offers "Paid by Org Demo Wellness Collective". |

Also for SCRUM-241 (org-admin reconciliation view): the demo org has a settled retainer invoice
(last calendar month, one line against the existing "Org Retainer Demo Session") and an open,
still-accruing one (current calendar month, a second held session seeded specifically for it) —
visit `/organizations/1/reconciliation` as `org_demo_admin` to see both, and expand either row to
see its lines.
SCRUM-420 adds "Org Retainer Demo Group" (PAID, per session, run by `org_demo_counsellor`, with
`org_demo_member` as its one member, accepting organisation-sponsored members since SCRUM-595) and a held
session of it yesterday. SCRUM-616: a retainer covers no group place now, so the held session bills nothing; the open
invoice carries a hand-seeded line for it as the code before SCRUM-616 wrote it, shown as "Group session on <date>"
without naming the member (USD 30.00: 27.00 to the counsellor, 3.00 fee) -- `php artisan
organizations:report-group-overbilling` lists it (`retainer_covers_no_groups`; real, so `--fix` needs
`--include-old-rule`), and the session counts as paid for the member. The group's payments are simulated from the seed
on, and a session of it is active now.

**Retainer for one-to-one therapy only (SCRUM-616)** -- see
`documentation/features/group-payments-and-organisation-cover.md`:

| Account | Password | What to try |
|---|---|---|
| `org_demo_member` | `password` | Retainer billing with group therapy and a USD 100 cap: the retainer covers one-to-one therapy; group places only per use. "Org Retainer Demo Therapy (Per Therapy)" and "(Per Session)" are covered, and their Payment section offers "I'll pay for this therapy myself" (confirmed first; once only; the running session stays covered). "Org Retainer Demo Therapy (Paying Myself)" (PAID, per therapy, USD 80, with `org_demo_counsellor`) was already turned down: it shows "You chose to pay for this therapy yourself..." and a Pay control. In "Org Retainer Demo Group" no "covered"; its session now offers "Paid by Org Demo Wellness Collective" per use. |
| `org_demo_payperuse_member` | `password` | Unpaid member of "Org Per-Session Demo Group" (PAID, per session, USD 40 online / USD 150 in person, accepts organisation-sponsored members, payments simulated, run by `org_demo_counsellor`). Its session now is in person, above their USD 100 group place cap: the session's details say "This session's price is above what your organisation pays for a group place..." and offer no "Paid by"; the group's own (online) price would be offered. |
| `org_demo_admin` | `password` | Members -> edit billing: "How the organisation pays"; for a retainer, the text on group places paid per use, with "Include group therapies" and the cap. |

**Group payments and organisation cover (SCRUM-594/595)** -- see
`documentation/features/group-payments-and-organisation-cover.md`:

| Account | Password | What to try |
|---|---|---|
| `org_demo_payperuse_member` | `password` | Their billing has a group place cap of USD 100: without a cap an organisation covers no group (SCRUM-616: and a retainer never does). A member (unpaid) of "Org Sponsored Demo Group" (PAID, per therapy, USD 40, accepts organisation-sponsored members, run by `org_demo_counsellor` and `org_demo_applicant` -- the second has no terms with the organisation). Its Payment section shows "Who pays for your place?" with "Paid by Org Demo Wellness Collective": choosing it and Continue charges the organisation's card on file at once (the group's payments are simulated, so no provider is called) -- USD 40, USD 20 to each counsellor less the fee. |
| `org_demo_member` | `password` | Created "Sponsorship Choice Demo Group" (PAID, USD 25, run by `org_demo_counsellor`) before the choice existed, so it shows "Not chosen yet, so not accepted" and the one-off "Accept them" / "Don't accept them" choice in its Payment section. Once chosen it can't be changed. |
| `org_demo_counsellor` | `password` | Sees "Organisation-sponsored members: Accepted ..." and that counsellors who join accept it, in the Payment section of "Org Sponsored Demo Group" -- never a payment choice. |

Creating a paid group as anyone (Create group therapy) now asks "Accept members whose organisation pays for them?"
(required) and no longer asks for a counsellors' percentage.

For SCRUM-245 (manual billing-suspension lift + failed-invoice retry): a separate "Suspended Demo
Collective" org (`suspended_demo_admin` / `password` owns it) is seeded currently billing-suspended
with a failed retainer invoice and a payment instrument on file — log in as the super admin
(`mr_robertamoah`) and visit `/administrator/organization-billing` to retry its settlement or lift
the suspension.

For SCRUM-285 (TT-3.1e-f, guardian video-consent UI): a deterministic minor client, their
guardian, and a counsellor, on an individual therapy already set to `PER_THERAPY` consent mode
with an immediately in-progress online session, deliberately left WITHOUT a grant:

| Username | Password | Purpose |
|---|---|---|
| `video_consent_demo_minor` | `password` | The therapy's own client (`dob` set to 15 years ago). Log in and try "join video" on "Video Consent Demo Therapy" to see the consent-required banner before the guardian approves. |
| `video_consent_demo_guardian` | `password` | Guardian of the minor above. Log in, open the therapy's "video consent" tab to approve/revoke consent and view the audit trail. |
| `video_consent_demo_counsellor` | `password` | Dr. VideoConsent DemoCounsellor — the assigned counsellor, who can also switch the consent mode (PER_THERAPY/PER_SESSION) from the same tab, but cannot approve/revoke consent itself. |

## Video call (SCRUM-279, TT-3.1f)

A plain adult client + counsellor pair, no guardian-consent complexity at all (the
`video_consent_demo_*` accounts above are deliberately minor-focused) — for simply trying the
base "join video" flow, across whichever provider `VIDEO_PROVIDER` is currently configured to:

| Username | Password | Purpose |
|---|---|---|
| `video_call_demo_client` | `password` | An adult client. Log in and try "join video" on "Video Call Demo Therapy" — no consent gate to clear first. |
| `video_call_demo_counsellor` | `password` | The assigned counsellor. |

"Video Call Demo Therapy" already has an immediately in-progress, online session. See
`documentation/features/scrum-26-video-calling.md` for the full feature write-up, including the
known limitation that this dev environment has no real Daily/Chime credentials configured, so a
live media connection can't be manually verified end-to-end without populating them first.

**Without provider keys (SCRUM-458):** set `VIDEO_PROVIDER=fake` in `.env.docker` (local only -- refused anywhere
else) and run `docker compose up -d --force-recreate php`. Open "Video Call Demo Therapy" → its chat page
(`/therapies/{id}/chat`) → "join video". The call uses your own camera and microphone (or a drawn placeholder if
there is none). From the browser console, on the Vite dev server only, `window.__ttFakeVideo` simulates the rest:
`setQuality('good'|'poor'|'bad'|'unknown')`, `addParticipant()`, `state()`, and (SCRUM-459) the connection controls:
- `simulateReconnecting(true)` / `simulateReconnecting(false)` -- the provider reconnecting by itself; the call stays
  up and shows "Reconnecting…".
- `dropRecoverable()` -- a recoverable drop: the call rejoins automatically ("Reconnecting… (attempt N)"), up to 3
  attempts within 60s, then "We couldn't reconnect" with "try again".
- `stopTerminal('ejected'|'removed')` -- taken out ("You were taken out of this video call"), never rejoined;
  `stopTerminal('meeting-ended'|'room-expired')` -- "Video call ended", never rejoined.
- `failNextJoin(name = 'NotReadableError', times = 1)` -- the next `times` joins fail after the join call succeeded
  (the media stage). Call it **before** `dropRecoverable()`: a device error (`'NotAllowedError'`, `'NotReadableError'`,
  ...) stops the rejoin at once; any other name (`'TimeoutError'`, `'Error'`) is retried once more at most.
  `failNextJoin(null)` clears it.

Audio only on a weak connection (SCRUM-460):
- `setQuality('bad')` pauses your camera at once (`setQuality('poor')` after ~10 s); the microphone stays on. You see
  "Video paused to keep your call going -- audio continues" with "Turn video back on", and your own tile says "Video
  paused -- weak connection". `setQuality('good')` brings the camera back after ~30 s -- only if the app paused it,
  only if the Reverb connection stayed up meanwhile, and at most twice per call (after that, only the button). A
  camera you turned off yourself is never touched.
- The "audio only" button (any participant, watchers included) turns your camera off and stops receiving everyone
  else's video ("Saving data -- video is off. Audio continues."; other tiles say "Video hidden to save data");
  "Turn video back on" undoes it (and turns your camera back on if it was on).
- An automatic rejoin (`dropRecoverable()`) keeps your own camera-off and mute, the app's pause and audio only.
- `addParticipant()` returns a tile id, e.g. `'fake-remote-1'`; then `setRemoteVideo(id, false)` shows "Camera off"
  on that tile, and `setRemoteNetworkPause(id, true)` turns it into "Video paused -- weak connection" (the label
  shows only while that person's video is off). It clears with `setRemoteNetworkPause(id, false)`, with
  `setRemoteVideo(id, true)`, or with `removeParticipant(id)`. Pass anything other than a boolean -- e.g.
  `setRemoteNetworkPause(id, { ttNetworkPause: 'yes' })` -- to check a malformed message is ignored.
- `state()` also reports `videoOn` (your camera), `receivingVideo` / `audioOnly`, `sentNetworkPause` (the last flag
  your browser sent to the others, `null` if none) and each remote's `videoOn`.

Two browsers on the fake don't see each other. Set `VIDEO_PROVIDER` back afterwards.

Step-by-step scripts for every weak-connection behaviour (quality, reconnect, rejoin guard, audio only, peer labels)
and what a good result looks like: `documentation/features/scrum-28-video-weak-connections.md` (SCRUM-28).

## Group video call + participant removal + speaking permission (SCRUM-308/309/310, TT-3.2a/b/c; SCRUM-327)

A FREE, non-strict-gated GroupTherapy with one active counsellor, its own (non-minor) creator, and
three ordinary members (adult, minor, anonymous) — for trying group "join video", the
counsellor-only "remove participant" control, and raise-hand / let-speak moderation:

| Username | Password | Purpose |
|---|---|---|
| `group_video_call_demo_counsellor` | `password` | The group's assigned counsellor. Sees "join video" and, once in the call, a "remove" control on every other participant's tile. |
| `group_video_call_demo_creator` | `password` | The group's own creator (an adult client). Sees "join video" too (per TT-3.2's own v1 scope: counsellors, plus the creator, optionally). |
| `group_video_call_demo_member` | `password` | An ordinary adult member. Sees "join video" and joins receive-only (watching); can raise a hand and, once a counsellor lets them speak, unmute (with a one-time "you'll be heard and seen" warning) and turn the camera on (SCRUM-327). |
| `group_video_call_demo_minor_member` | `password` | An ordinary member who is a minor. Needs a guardian's video consent (SCRUM-313): on the group's chat page they see "ask a parent or guardian" instead of "join video" until `group_video_call_demo_guardian` approves it; then they join receive-only like any member, offered "raise hand" only if the guardian chose "also speak" (SCRUM-329). |
| `group_video_call_demo_anonymous_member` | `password` | An ordinary member who joined anonymously. Shown as "Anonymous" in the call; if let speak, gets audio only — no camera button. |
| `group_video_call_demo_minor_creator` | `password` | Creator of a SEPARATE group ("Group Video Call Demo (Minor Creator)"), created while a minor. Needs a guardian's video consent the same way (SCRUM-313). |
| `group_video_call_demo_guardian` | `password` | Guardian of both minors above (SCRUM-288): without an active guardian their therapies would be paused. Answers their group video consent from `/therapies` → Ward Section → Group Therapies → **video consent** under each group (SCRUM-313). SCRUM-610: that list (and the guardian hub's) shows "Group Video Call Demo" -- which their ward only joined as a member -- by its name with "Only its own members can open it" and no link, and "Group Video Call Demo (Minor Creator)" -- which their ward created -- with a **View** link that opens it. |

"Group Video Call Demo" already has an immediately in-progress, online session. Same known
limitation as the 1:1 video call fixture above (no real Daily/Chime credentials in this dev
environment, so join succeeds up to minting/room-creation only) — see
`documentation/features/scrum-27-group-therapy-video.md`.
The same group call works with `VIDEO_PROVIDER=fake` for the weak-connection scripts in
`documentation/features/scrum-28-video-weak-connections.md` (SCRUM-28), and for keeping the speaking floor across an
automatic rejoin (`group_video_call_demo_counsellor` grants, `group_video_call_demo_member` drops and comes back) in
`documentation/features/scrum-462-keep-floor-across-rejoin.md` (SCRUM-462).

## Dob-change approval (SCRUM-294, TT-4.10e)

A minor's boundary-crossing dob edit is deferred to a `dobChange`-type Request needing approval,
surfaced through the existing generic Requests list/modal (the same one used for guardianship,
counsellor-verification, etc.) rather than a new dedicated UI.

**Guardian-addressed path**: reuses `video_consent_demo_minor` / `video_consent_demo_guardian`
above (the minor already has an active guardian) — no separate seed needed. Log in as the minor,
edit dob on Profile → Update, confirm the pending-approval banner and unchanged displayed dob; log
in as the guardian, open Requests, and accept/reject.

**No-guardian / any-admin path**: a minor with no guardian at all and an already-pending null-`to`
dobChange request, so this path is reachable without hand-building data through `tinker` first.

| Username | Password | Purpose |
|---|---|---|
| `dobchange_demo_no_guardian` | `password` | Minor (`dob` set to 15 years ago) with no Guardianship record and an already-PENDING dobChange request (`data.newDob` set to 30 years ago). Log in as the super admin (`mr_robertamoah`) and open Requests to see and act on it immediately. |

**Multi-guardian path** (TT-4.10f/SCRUM-295): a minor with TWO active guardians and an
already-pending dobChange request addressed to only the first, so "any one of a ward's guardians
may respond" is reachable without hand-building data through `tinker` first.

| Username | Password | Purpose |
|---|---|---|
| `dobchange_demo_multi_guardian` | `password` | The minor (`dob` set to 15 years ago), with an already-PENDING dobChange request addressed to `dobchange_demo_first_guardian`. |
| `dobchange_demo_first_guardian` | `password` | The guardian the request is addressed to (`to`) — can see and act on it as one of the ward's guardians (since SCRUM-512 a dobChange is listed only through a live guardianship, never through `to` alone). |
| `dobchange_demo_second_guardian` | `password` | A second, equally-valid guardian of the same minor, NOT named in the request's `to` — log in as this account and open Requests to confirm the request is still visible and actionable. |

## Age verification (SCRUM-289/TT-4.11)

A user can optionally submit a self-attestation (+ an optional supporting document) strengthening
their claimed `dob`, reviewed by any admin through the same generic Requests list/modal. Before
this seed existed, no demo user had a `dob` set at all, so exercising this golden path required
hand-picking a dobChange fixture (`dobchange_demo_no_guardian`, built for a different feature) or
building a user via `tinker` first.

| Username | Password | Purpose |
|---|---|---|
| `age_verification_demo_user` | `password` | Adult (`dob` set to 25 years ago) with an already-PENDING `ageVerification` request (self-attestation only, no document). Log in as the super admin (`mr_robertamoah`) and open Requests to see and act on it. To try the document-upload path, log in as this account instead, go to Profile → Age Verification → submit another statement, and attach any small image/PDF. |

**Passwords (SCRUM-35)**: every seeded account's password, `password`, is shorter than the password rules, so after
signing in the profile shows "Your password could be stronger" -- expected. Changing it (e.g. to `quiet harbour
2026`) clears it.

## Email verification notice (SCRUM-41)

| Username | Password | Purpose |
|---|---|---|
| `unverified_email_demo` | `password` | Adult with an email (`unverified.email.demo@example.com`) that isn't verified: every page shows "Please verify … / send the link"; the link arrives in Mailpit. |
| `no_email_demo` | `password` | Adult with no email at all (how every account starts): every page shows "Add an email … / add an email", linking to the profile. |

## Two-factor sign-in (SCRUM-34)

| Username | Password | Purpose |
|---|---|---|
| `two_factor_demo` | `password` | Two-factor sign-in on, with the fixed key `TALKTHERAPYDEMOTWOFACTORSEEDKEYA` (add it to an authenticator app, or see `documentation/features/scrum-34-two-factor-sign-in.md` for a one-line command that prints the current code) and single-use recovery codes `demo1-aaaaa`, `demo2-bbbbb` … `demo8-hhhhh`. Sign in → the code page. As the super admin: Administrator → Users → search for this account → *Reset two-factor* (in its row) → your password → *schedule reset* (it applies after 48 hours unless cancelled -- SCRUM-424). Seed inside Docker (`docker compose exec php php artisan migrate:fresh --seed`): the key is encrypted with the seeding environment's `APP_KEY`, and the host's `.env` has a different one. |
| `two_factor_reset_demo` | `password` | SCRUM-424: two-factor on (same demo key and recovery codes as `two_factor_demo`) with a reset scheduled by the super admin (reason `DEMO-424`), due 48 hours after seeding. The admin users list shows "reset …" in its Two-factor column with *Cancel reset* in its row; signed in, the profile's Two-Factor section shows the notice and *Cancel the reset*; signing in with a code cancels it. Reseed (or schedule a new one) after it's cancelled or applied. |

## Testing the registration/verification flow

The other seeded accounts all skip email verification. To test registration or the
verification email itself, register a new account through the UI with any email address — the
app sends real emails through **Mailpit** in this dev environment, not out to the internet.
View them at **http://localhost:8027**.

## Keeping this file current

When a feature needs its own seed data to be testable via the UI (a new model, a new state that
doesn't exist in the current seeder, a specific edge case), add it to `DatabaseSeeder.php` (or a
dedicated seeder it calls) rather than requiring manual setup, and document it in that feature's
`documentation/features/<feature-slug>.md` — see "Feature documentation" in `CLAUDE.md`.

## Report review demo (SCRUM-340)

"Report Demo Group Therapy" is created by `maria_garcia` and counselled by Dr. Emma Williams. Its
members `amy_taylor` and `robert_miller` are anonymous. It has one finished session, "Report Demo
Session", with:

- public messages;
- a confidential message from amy_taylor to the counsellor, and the counsellor's confidential reply;
- a confidential message from robert_miller (which must stay hidden from a reviewer);
- a confidential message from amy_taylor that was deleted for everyone.

`maria_garcia` has filed three reports on the group:

- **open, naming amy_taylor:** the conversation can be read;
- **open, naming nobody:** record a reported person first;
- **dismissed, with history:** can be reopened.

Review them as the super admin at `/administrator/reports`. See
`documentation/features/scrum-340-338-complaint-review-and-license-retention.md`.


## Suspension demo (SCRUM-359)

All of these share the password **`password`**.

| Username | What it is |
|---|---|
| `suspension_demo_admin` | A second **super admin**. It "applied" the seeded suspensions, so the main super admin (`mr_robertamoah`) is the one who can decide the waiting appeal — the admin who applied a suspension never may. |
| `suspension_demo_client` | A client with therapies with the two counsellors below. Has an old, already-ended account suspension (7 days, two weeks ago). |
| `suspension_ready_counsellor` | A counsellor whose report (filed by `suspension_demo_client`, "[Suspension demo: ready to suspend]") is resolved with "suspension recommended" and nobody suspended yet. Its therapy has an upcoming session in 3 days, and `suspension_waiting_client` has a pending request to them — suspending them fails the session and declines the request. |
| `suspension_waiting_client` | A client waiting on a request to `suspension_ready_counsellor`. |
| `suspension_demo_normal_admin` | A **normal** (not super) admin: sees `/administrator/suspensions` but can't apply, lift or decide anything. |
| `suspended_counsellor_demo` | A counsellor whose **counsellor role** is suspended for 30 days. Signs in normally and can use TalkTherapy as a client; is hidden from counsellor search. |
| `suspended_client_demo` | A client whose **whole account** is suspended until lifted, with an **appeal waiting**. Every page sends them to `/suspended`. |

Try it as `mr_robertamoah`: open `/administrator/reports?status=resolved`, open the
"ready to suspend" report and suspend the counsellor; or go to `/administrator/suspensions` to
decide the appeal or lift a suspension. See
`documentation/features/scrum-359-362-suspension-and-report-hardening.md`.

## Admin read log (SCRUM-360)

Three entries by `mr_robertamoah` (reading "Report Demo Session"'s messages, a message's replies,
and a licence document when one is seeded), so `/administrator/content-accesses` has something to
show. Reading any private therapy you aren't part of adds more. `suspension_demo_normal_admin` can't
open the page. See
`documentation/features/scrum-360-361-363-316-254-admin-read-log-privacy-and-suspension-followups.md`.

## Closed accounts (SCRUM-367)

Two closed (deleted) accounts, password **`password`** (they can't sign in while closed):

| Username | What it is |
|---|---|
| `closed_account_demo_old` | Closed 31 days ago. The next run of the daily anonymisation job erases its personal details; it then shows as "Deleted user". |
| `closed_account_demo_recent` | Closed yesterday. Kept until its 30 days are up. |

Run the job by hand with
`docker compose exec php php artisan tinker --execute="App\Services\AppService::new()->anonymiseClosedAccounts();"`.
See `documentation/features/scrum-367-privacy-access-hardening.md`.

## Therapy paused for a missing guardian (SCRUM-288)

A minor (15) whose only guardian was removed, so their individual therapy and their group are
paused: they (and the counsellor of the 1:1) can read everything, but every write is refused with
`guardian_required`. All passwords are **`password`**.

| Username | What it is |
|---|---|
| `paused_minor` | Jordan Avery, 15, no guardian. Client of "Paused Minor Demo Therapy" (a held session with two messages to read, and an upcoming session that stays booked but can't be started) and a member of "Paused Minor Demo Group" (a session in progress). Adding a guardian from the profile page resumes both. |
| `paused_minor_demo_counsellor` | Counsellor of the paused 1:1 (read-only there too) and of the group (unaffected there). |
| `paused_minor_demo_group_member` | An adult member of the group, who carries on as normal. |

Note: a missing date of birth counts as a minor (SCRUM-288), so a client with no date of birth and no
guardian is paused too. The seed therefore gives every demo adult that had none an adult date of
birth (30 years ago), so the demos keep working -- except `no_dob_demo_user` below. Run
`docker compose exec -u www-data php php artisan guardians:report-unguarded-minors` to list anyone paused.

## Safeguarding exceptions (SCRUM-381)

Built on the SCRUM-288 demo above. All passwords are **`password`**.

| Username | What it is |
|---|---|
| `paused_minor` | Still paused. `paused_minor_demo_counsellor` has a **pending request** for a safeguarding exception for them on "Paused Minor Demo Therapy" (proposed: 14 days). |
| `safeguarding_exception_minor` | Casey Morgan, 15, no guardian, carrying on under an **active exception that ends in 2 days** (granted by `mr_robertamoah` 12 days ago). Client of "Safeguarding Exception Demo Therapy" (counsellor: `paused_minor_demo_counsellor`) and an **anonymous** member of "Paused Minor Demo Group" -- its counsellor sees them only as "Anonymous". The next hourly reminder sweep sends the 3-day heads-up. |
| `mr_robertamoah` | The super admin: approves/rejects the request, grants, renews and ends exceptions at `/administrator/safeguarding-exceptions` (or from the requests list). |
| `suspension_demo_normal_admin` | A normal admin: sees the page and the audit list, but can't grant, renew, end or answer a request. |

See `documentation/features/scrum-381-safeguarding-exception.md`.

## An account with no date of birth (SCRUM-382)

| Username | What it is |
|---|---|
| `no_dob_demo_user` | NoDob Demo, email verified, no date of birth, no therapy or group. Password **`password`**. Opening "create a therapy" shows "You must set your date of birth before you can create a therapy." Setting an adult date of birth on the profile page lets them create one. It is the one seeded account the seed leaves without a date of birth, so it shows up (with nothing open) in `guardians:report-unguarded-minors`. |


## Leaving a group, and group invitation links (SCRUM-73, SCRUM-383)

"Leave Demo Group Therapy" -- private and **PAID** (50 USD per therapy, 70% to counsellors; a FREE
group must be public, so the earlier FREE-and-private seed couldn't be edited), with no strict payment
gate, `allow_anyone = false` (a rejoin needs the creator's approval again), not anonymous as a group,
in session, 5 member places, 2 counsellor places. The anonymous member, the minor member and the
former member each have a SUCCESS payment for it. It has a held
session with a message from each of the counsellor, the former member (stored as anonymous) and the
anonymous member. All passwords are **`password`**.

| Username | What it is |
|---|---|
| `leave_demo_creator` | Lena Creator, the group's creator. Can't leave (end or delete instead). Sees the **counsellor links** and **member links** panels in the Participants tab, each with one seeded active link. Gets the "a member left your group" notice. |
| `leave_demo_counsellor` | Dr. Leo Counsellor, the group's active counsellor. Gets the "a member left" notice; can't leave as a member. |
| `leave_demo_anonymous_member` | Ada Hidden, a current member who joined **anonymously** -- shown to others as "Anonymous", and named that way in the leave notice. Can leave. |
| `leave_demo_minor_member` | Milo Minor, 15, a current member (`was_minor_at_join` set) with guardian `leave_demo_guardian`. Leaving tells the guardian in neutral wording. |
| `leave_demo_guardian` | Gail Guardian, `leave_demo_minor_member`'s guardian. |
| `leave_demo_former_member` | Felix Former, **left three days ago** (`left_at` set). Their message in the session stays, shown as anonymous. Opening the (private) group shows only a "You left this group" box: report the group, or "ask to join again" (sends a membership request, since the group needs approval). Can't become one of its counsellors. |
| `leave_demo_invitee` | Ivy Invitee, not in the group -- use the seeded **member link** as her (`/links/{uuid}`). |
| `leave_demo_link_counsellor` | Dr. Lara Linkcounsellor, a verified counsellor not in the group -- use the seeded **counsellor link** as her. |

The two links' uuids (each works once). In the current local database (group id 16, restored
2026-11-05 after QA) they are:
- member link: `http://localhost:8000/links/61daf278-476b-40fd-b722-71f70d9f5fd7`
- counsellor link: `http://localhost:8000/links/092b478b-cb3d-43f4-b41e-16bcf95602d3`

A fresh seed makes new ones; print them with:
```bash
docker compose exec -u www-data -e HOME=/tmp php php artisan tinker --execute='
$g = App\Models\GroupTherapy::where("name", "Leave Demo Group Therapy")->first();
echo "group {$g->id}\n";
App\Models\Link::where("for_type", App\Models\GroupTherapy::class)->where("for_id", $g->id)->get()->each(fn ($l) => print("{$l->type} {$l->state} http://localhost:8000/links/{$l->uuid}\n"));'
```
To put the demo back without a full reseed (the group private and PAID, the seeded memberships and
payments, fresh links), use the seeder's own helpers from tinker:
`DatabaseSeeder::LEAVE_DEMO_PAYMENT_DATA`, `(new DatabaseSeeder)->seedLeaveDemoMemberships(...)` and
`->seedLeaveDemoLinks($group, $creator)`, after deactivating the old links.

See `documentation/features/scrum-73-leave-group-therapy.md`.

## Admin area: requests to resolve and the overview (SCRUM-387, SCRUM-49)

Log in as the super admin (`mr_robertamoah`) or as the normal admin `suspension_demo_normal_admin`
(password `password`) and open `/administrator`. `DatabaseSeeder::createAdminAreaDemoData()` adds
what nothing else seeds, so every queue type and every to-do count has something to show:

| Username | Password | What it is |
|---|---|---|
| `admin_area_verify_counsellor` | `password` | Dr. Verify Demo, unverified, with a **pending counsellor verification request** (two licences, no documents), addressed to the super admin like the app does. Shows in "Requests to resolve" and on `/administrator/counsellor-verification`. |
| `admin_area_org_owner` | `password` | Owner of **Verify Demo Organisation** (unverified), which has a **pending organisation verification request**. Any admin can see and answer it in the queue. |
| `admin_area_payout_counsellor` | `password` | Dr. Payout Failed: a **FAILED payout** whose earning is still waiting to be paid again, and a **FAILED refund** on a payment by `payout_demo_client` (with the provider's reason, listed under "Failed refunds" on `/administrator/refund-requests`). |

The rest of the queue and counts come from the demo data above: the age verification
(`age_verification_demo_user`), the dob change with no guardian, the pending refund request, the
counsellor's safeguarding exception request for `paused_minor` (super admins only), the open
reports, the suspension appeal and the billing-suspended organisation.

`DatabaseSeeder::createAdminAreaQaDemoData()` (SCRUM-387 QA) adds:

| Username | Password | What it is |
|---|---|---|
| `suspendable_demo_admin` | `password` | A **normal administrator** named in a resolved report ("suspension recommended") by `suspension_ready_counsellor`, about "Suspension Demo Therapy (administrator to suspend)". The super admin can suspend them from that report (only a super admin can't be suspended). |
| `involved_demo_super_admin` | `password` | A **second super administrator** who is also an ACTIVE counsellor (Dr. Involved DemoSuperAdmin) of "Paused Minor Demo Group", where `paused_minor` is a member. `paused_minor`'s safeguarding exception request shows to them only as one they are involved in: no name, no therapy, no buttons. `mr_robertamoah` can still answer it. |

It also adds two testimonials by `suspension_demo_client` (one in use on the home page, one not)
and the how-to "Answering a request" (page "Check Requests", two steps), for Content > Testimonials
and How-tos.

**Local database top-up (2026-11-06):** the local database predates these, so they were added with
the seeder's own code under `Model::unguarded()`, as `www-data` in tinker
(`(new DatabaseSeeder)->createAdminAreaQaDemoData($superAdmin)`), plus the failed refund's status
history row. The seeded safeguarding request for `paused_minor` had been answered during QA, so a
fresh pending one (the same as the seeder's) was added the same day.

See `documentation/features/scrum-387-admin-area.md`.

## Counsellor verification renewals (SCRUM-31)

Every verified counsellor above gets an end date 12 months from seeding
(`DatabaseSeeder::giveVerifiedCounsellorsAnEndDate()`, the same pass the backfill migration makes),
so they all show "Verified". `DatabaseSeeder::createCounsellorVerificationRenewalDemoData()` then
adds one counsellor in each renewal state, each with a short history:

| Username | Password | What it is |
|---|---|---|
| `renewal_due_counsellor` | `password` | Dr. Due Renewal: verified a year ago, **ends in 20 days**, not reminded yet (run the reminder sweep to send the 30-day reminder). In the overview's renewals count and on the Renewals list. |
| `reverifying_counsellor` | `password` | Dr. Reverifying Renewal: **ends in 10 days**, already reminded, with a **pending re-verification request** (two licences, no documents) to accept or reject. |
| `lapsed_counsellor` | `password` | Dr. Lapsed Renewal: **ended 3 days ago**. Still has an in-session therapy, "Renewal Demo Therapy (counsellor's verification ended)", with `renewal_demo_client`, which carries on; can't take on anyone new. |
| `revoked_counsellor` | `password` | Dr. Revoked Renewal: **revoked yesterday** by the super admin, with a reason. Shows "Verification ended" to the public and "Verification revoked" to themselves and admins. |
| `renewal_demo_client` | `password` | The client in the lapsed counsellor's therapy, and owner of **Renewal Demo Public Therapy (no counsellor yet)** -- public and waiting for a counsellor, to try offering help as `lapsed_counsellor` or `revoked_counsellor` (refused). |

`unverified_counsellor` (above) is the never-verified case: "Not verified yet", can't take on clients.

**Local database top-up (2026-11-06):** the migrations' backfill gave the existing local counsellors
their end dates, and the five accounts above were added with the seeder's own method in tinker as
`www-data` (the public therapy separately). Browser QA then revoked `renewal_due_counsellor`, accepted
`reverifying_counsellor`'s request (renewed to a year after its old end) and added a session "QA lapsed
session" to the lapsed counsellor's therapy; a reseed restores them.

See `documentation/features/scrum-31-counsellor-verification-renewal.md`.

## Ranking, card buttons and offers (SCRUM-113, SCRUM-114, SCRUM-389)

`DatabaseSeeder::createDiscoveryDemoData()` (after the renewal accounts):

| Username | Password | What it is |
|---|---|---|
| `discovery_demo_user` | `password` | Saved preferences: one case and one language. "Discovery Demo Therapy (matches)", "Discovery Demo Group (open)" and Dr. Discovery Helper match -- first on Home and `/public-therapies`, labelled. |
| `discovery_demo_creator` | `password` | Creates the public groups: **(open)** (Join), **(ask to join)**, **(full)**, **(ended)**, **(counsellor not verified)** (run by `lapsed_counsellor`: not taking members), **(needs a counsellor)** (Offer to help) and **(offer waiting)** -- a pending offer to help from `discovery_demo_counsellor` to accept in Requests. |
| `discovery_demo_counsellor` | `password` | Dr. Discovery Helper, verified, with the matching case and language: sees "Offer to help" on cards and pages, and has **My Dashboard** (`/counsellor/dashboard`, SCRUM-391) with "Therapies you could help" filled. SCRUM-501: the dashboard's "Open to offers" lists `discovery_demo_client`'s two private therapies open to offers first (they share this counsellor's case, so they carry the match mark), then `discovery_demo_minor`'s; each card has "Offer to help" and "View details" (the preview on the therapy's page). |
| `discovery_demo_client` | `password` | Owns the public therapies "Discovery Demo Therapy (matches)" and "(other)", both waiting for a counsellor ("find a counsellor"). SCRUM-500: also the private "Discovery Demo Therapy (open to offers)" (open, story shown to offering counsellors) and "Discovery Demo Therapy (private, not open)". SCRUM-501: and "Discovery Demo Therapy (anonymous, open to offers)" (anonymous, open, story **not** shown -- the preview says the client chose not to share it). The two open ones have `discovery_demo_counsellor`'s case. |
| `discovery_demo_minor` | `password` | SCRUM-500: 15, with `discovery_demo_guardian` as active guardian. Owns the private "Discovery Demo Minor Therapy (open to offers)", and "Discovery Demo Minor Therapy (offers off by guardian)" -- the guardian's block is on, so turning offers on there is refused. |
| `discovery_demo_guardian` | `password` | SCRUM-500: `discovery_demo_minor`'s active guardian -- can turn "open to offers" (and/or `offersShowStory`) off on the minor's therapies (`PATCH /therapies/{id}/open-to-offers`, `openToOffers: false`), which also blocks the minor turning it back on, and lift that block (`DELETE /therapies/{id}/open-to-offers/guardian-block`) -- never turn it on. SCRUM-501: on each of the minor's therapy pages, the "Offers from counsellors" panel does this ("Turn off offers", "Stop showing the story", "Allow again"). |

**Local database top-up (2026-11-07):** added with the seeder's method in tinker (unguarded, as
`www-data`). Browser QA then joined "(open)" anonymously and asked to join "(ask to join)" as
`discovery_demo_user`, sent offers from `discovery_demo_counsellor` (and the creator accepted the
"(offer waiting)" one), and sent a request from `discovery_demo_client`; a reseed restores them.

See `documentation/features/scrum-113-114-389-ranking-cards-offers.md`.

### Quick help chat (SCRUM-33)

`DatabaseSeeder::createHelpDemoData()` (after the discovery accounts):

| Username | Password | What it is |
|---|---|---|
| `help_demo_user` | `password` | Akosua, an adult in Ghana with a language set. Taps **I need help now**; has one earlier help chat (ended, read-only) with Dr. Efua Help -- not yet invited, so Dr. Efua Help can **Invite to a regular therapy** from it -- and one from over a year ago whose messages the retention sweep has deleted (TT-4.4c). |
| `help_demo_minor` | `password` | Kofi, 15: a minor's help chat is text only (audio needs a guardian's consent). |
| `help_demo_counsellor` | `password` | Dr. Efua Help, verified and **available for urgent help** for 4 hours from seeding (switch on again from **My Dashboard → Urgent help**). |
| `help_demo_counsellor_two` | `password` | Dr. Yaw Help, the same -- so two counsellors are rung (first to accept wins). |
| `help_demo_prank` | `password` | Ama (SCRUM-398): asked anonymously, nobody answered, and Dr. Yaw Help reported it as a prank -- an open report in **Administrator → Reports**, shown as "Anonymous" until an admin presses **Show who asked** (recorded). |

Outside production only: a clearly fake Ghana emergency number, "TEST ONLY - not a real number" (0000).
Replace it with Ghana's verified number(s) in **Administration → Emergency numbers** before release.

**Local database top-up (2026-11-08):** added with the seeder's method in tinker (as `www-data`).
Browser QA then had `help_demo_user` ask and chat with `help_demo_counsellor` (ended); a reseed
restores them.

See `documentation/features/scrum-33a-help-chat-core.md`.

## Safety flags (SCRUM-32, TT-4.3a)

Counsellors' safety flags. The feature is **off by default**: set `SAFETY_FLAGS_ENABLED=true` in
`.env.docker` and recreate the php, queue and reverb containers to see it. Seeded by
`DatabaseSeeder::createSafetyFlagDemoData`.

| Username | Password | What it's for |
|---|---|---|
| `safety_demo_counsellor` | `password` | Dr. Esi Safety, verified. Counsels the three below and raises flags from their therapies and group. |
| `safety_demo_minor` | `password` | Kwame, 15, in "Safety Flag Demo Therapy". Has an **open imminent** flag nobody has acknowledged yet, and an earlier **resolved** one (TT-4.3b). |
| `safety_demo_guardian` | `password` | Abena, the minor's guardian. Receives a "please check in with Kwame" notice when an administrator sends it, or when it goes out automatically (TT-4.3c). |
| `safety_demo_member` | `password` | Yaa, an anonymous member of "Safety Flag Demo Group". Has an **urgent** flag `suspension_demo_admin` is handling. |
| `safety_demo_client` | `password` | Kojo, an adult in "Safety Flag Demo (raise one)". No open flag, so you can raise one. A **withdrawn** flag is already there (TT-4.3b). |


## What we hold about you (SCRUM-50, TT-8.2)

`/profile/your-data` with something in every category. Seeded by `YourDataSeeder` (called at the end of
`DatabaseSeeder`; safe to run again on its own: `docker compose exec -u www-data php php artisan db:seed --class=YourDataSeeder`,
skipped once `your_data_demo` exists).

| Username | Password | What it's for |
|---|---|---|
| `your_data_demo` | `password` | An adult client, with a new email waiting for confirmation (`your.data.new@example.com`, shown masked). "Your Data Demo Therapy" (going on: a session, 2 messages, a GHS 150.00 payment), "Your Data Demo Anonymous Therapy" (ended), "Your Data Demo Deleted Therapy" (deleted, shown as still held), an urgent help chat (never counted or listed), "Your Data Demo Group" (joined anonymously), a ward, an age check accepted 5 days ago (its document is deleted when the identity-document period, counted from that decision, runs out), 3 notifications. The super admin opened the therapy, a session's messages and a message (listed), plus the group's page, the help chat and an urgent-help identity reveal (**not** listed). SCRUM-432: its "Download a copy" is refused while the new email waits (the card says so); the other two accounts download. Joined the group a week before seeding, so the group session counts. SCRUM-36/40 (`JournalSeeder`): 3 journal entries, and refund emails switched off ("What you're told about"). SCRUM-37 (`CheckInSeeder`): on "Your Data Demo Therapy", 4 answered PHQ-9s for the chart (the latest with a self-harm answer the counsellor hasn't marked as seen) and a GAD-7 waiting for an answer. |
| `your_data_demo_ward` | `password` | The ward (15). Their page shows 1 guardian and none of `your_data_demo`'s data; so does their downloaded copy (SCRUM-432). SCRUM-36/38: 1 journal entry (their guardian sees nothing of it); no waiting email, so they can export it as a PDF. |
| `your_data_demo_counsellor` | `password` | SCRUM-438: two session notes on "Your Data Demo Therapy" to export as a PDF ("Your notes"). Dr. YourData Counsellor, verified, counsellor of both therapies (1 client). A professional licence (kept) and a national ID (deleted on a date shown) from a verification accepted 3 days ago, a GHS 120.00 payout, and one administrator open of the licence. |
| `restore_guard_recent` | `password` | SCRUM-433 (`RestoreGuardSeeder`): no email; its last verified address `restore.guard.recent@example.com` was remembered 3 days ago, so "This wasn't me" would put it back. The super admin's users list shows "previously verified: … (remembered …)". |
| `restore_guard_old` | `password` | SCRUM-433: no email; `restore.guard.old@example.com` remembered with no date (as for accounts from before SCRUM-433), so it would never be put back -- support instead. The users list shows "(date not recorded)". |
| `journal_days_demo` | `password` | SCRUM-440 (`JournalDaysAndNotesSeeder`): a journal over 16 days (two pages of day notes), every fourth day with 3 entries; one entry says "anxious" (search). |

The seeded documents are rows only, with no stored file behind them.

## In-person sessions (SCRUM-443, `InPersonSessionSeeder`)

Seeded from existing accounts (password `password`), local and testing only; skipped if any of them is missing or under 18.

| Record | Who | What to try |
|---|---|---|
| "In-Person Demo Therapy" | client `john_davis`, counsellor `michael_chen` | Allows in-person. Its "In-Person Demo Session" (IN_PERSON, 3 days out, 10:00–11:00) meets at "Accra Mall, 2nd floor, Room 3 (opposite the bank)". Create or edit an in-person session (a pin and a landmark are required), or propose an in-person time as either side. |
| "In-Person Demo Group" | created by Dr. Michael Chen; members `john_davis`, `robert_miller` | Allows in-person; private. Its "In-Person Demo Group Session" meets at "Osu Community Centre, main hall (behind the clinic)". |

A minor (for example `your_data_demo_ward`) sees the in-person checkbox on their therapy form disabled, with the reason.

## In-person attendance (SCRUM-446, `InPersonAttendanceSeeder`)

Added to the in-person demo above (password `password`), local and testing only; skipped if `michael_chen`,
`amy_taylor` (an adult), "In-Person Demo Therapy" or "In-Person Demo Group" is missing. Both sessions end **one hour
before the seeder runs**, so their 48-hour attendance window is open. **The window expires**: once it has, re-run the
seeder on its own to move both sessions back to an hour ago, put their status back, clear their marks and lift the
"marked absent" notice's hourly limit for the demo users:

```bash
docker compose exec -T -u www-data php php artisan db:seed --class=InPersonAttendanceSeeder --force
```

| Record | Who | What to try |
|---|---|---|
| "In-Person Attendance Demo Session" in "In-Person Demo Therapy" | counsellor `michael_chen`, client `john_davis` | PENDING (never started), ended an hour ago. As `michael_chen`, mark `john_davis` present or absent; mark him absent and close the session as a no-show. As `john_davis`, see your own mark and the "marked absent" notice in the bell. |
| "In-Person Attendance Demo Group Session" in "In-Person Demo Group" | counsellor `michael_chen`; members `john_davis`, `robert_miller` (named) and `amy_taylor` (joined anonymously) | HELD, ended an hour ago. The register shows `amy_taylor` masked, as "Client (Anonymous User)". Marking a held session never changes its status or money, and it can't be closed as a no-show. |

`amy_taylor` is added to "In-Person Demo Group" as an anonymous member, so she is also in its upcoming
"In-Person Demo Group Session". The seeder dates the group's memberships before the session (the register lists who
was a member at the time); only the three demo members' memberships are touched, and if `amy_taylor` left the group
she is put back as an anonymous member. Both sessions have ended, so they are never the therapy's active session: open
them with "show details" under "Most Recent Sessions" (the newest 5).

## Accounts connected to Google (SCRUM-453, `GoogleSignInSeeder`)

Local and testing only; each skipped if it already exists. All are adults; the first two have a verified email. Their Google ids are
made up, so **"Continue with Google" only reaches them with a real Google OAuth client whose test Google account's id
(`sub`) is the one below** (set `GOOGLE_SIGN_IN_ENABLED=true`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` and
`GOOGLE_REDIRECT_URI`) — or in tests, with Socialite mocked. Any other Google account gets the neutral "no TalkTherapy
account connected" message.

| Username | Password | Google id (`google_id`) | Purpose |
|---|---|---|---|
| `google_only_demo` | none (Google is its only way in) | `demo-google-sub-1` | A password-less account: signs straight in with Google. Password sign-in is refused. |
| `google_2fa_demo` | `password` | `demo-google-sub-2` | Connected to Google with two-factor on (same fixed demo key and recovery codes as `two_factor_demo`): a Google sign-in still asks for the code. |
| `google_only_no_email_demo` | none | `demo-google-sub-3` | SCRUM-456: no password **and no email**, two-factor on (the same demo key) -- Google is its only way in. A super administrator's two-factor reset of it (Administrator -> Users) explains it must be done on the server and stays disabled; `php artisan user:two-factor-reset google_only_no_email_demo` says "after the reset, the Google account alone gets in" and asks before going on. |

SCRUM-455 (profile, with `GOOGLE_CONNECT_REDIRECT_URI` set too): `google_only_demo` is the account to try **"Set a
password"** on (Profile, "Set a password" card; the link lands in Mailpit) and to see the password-gated forms point
there instead of asking for a password; its "Disconnect" is disabled until it has one. `google_2fa_demo` (with its
password) can **disconnect** Google and connect it again. Any other seeded account with a password (for example
`john_davis`) can **connect** a Google account from its profile.

## Commission-free periods (SCRUM-468, `CommissionFreePeriodSeeder`)

Local and testing only. Each part is skipped once it exists (a period matched by its reason), so it can be added to an
existing local database on its own: `docker compose exec -u www-data php php artisan db:seed
--class=CommissionFreePeriodSeeder`. The dates are relative to the run that first created each period; deleting the
upcoming one (as the super admin) and running the command again recreates it 20 → 27 days ahead. Never a period
running now (every payment made while trying other features would otherwise be fee-free). Both created by the super
admin (`mr_robertamoah`).

| Period (reason) | Dates | Status | What it shows |
|---|---|---|---|
| "Demo: launch month thank-you (ended)" | 60 → 30 days ago (00:00 UTC) | ended | Listed on `/administrator/payouts`, "Commission-free periods"; neither End now nor Delete is offered. |
| "Demo: Mental Health Awareness week (upcoming)" | 20 → 27 days ahead (00:00 UTC) | upcoming | Inside the 30-day notice horizon: counsellors' Payouts section and dashboard Earnings card, and organisations' reconciliation page, show "No platform commission on payments made between … and …". A super admin can Delete it. |

Waived money, made during the ended period, so the labels can be seen:

| Account | Password | Purpose |
|---|---|---|
| `commission_free_demo_counsellor` | `password` | Dr. CommissionFree DemoCounsellor. Three pending GHS earnings: from `payout_demo_client`, GHS 100.00 with **no fee** ("Commission-free · GHS 10.00 waived") and GHS 50.00 with the usual GHS 5.00 fee; and GHS 50.00 with no fee (GHS 5.00 waived) from the organisation charge below. Visit their own profile (`/counsellor/{id}`), "Payouts". |
| `org_demo_admin` | `password` | `/organizations/1/reconciliation`, "Financed Sessions": a "Therapy with Dr. CommissionFree DemoCounsellor" row of GHS 50.00 dated inside the ended period, Platform Fee GHS 0.00 with **"Waived · GHS 5.00 waived"**. It is the seeder's own "Commission-Free Demo Org Therapy" (client `org_demo_payperuse_member`, counsellor `commission_free_demo_counsellor`); no other demo charge or balance changes. |

SCRUM-469: the same waived money (GHS 10.00 + GHS 5.00) is what the admin overview's "Commission given up (fee
waivers)" card shows -- as any administrator, `/administrator`, **All time**: GHS 15.00, all Platform-wide. No seeded
waived money falls under a per-counsellor period, so Per-counsellor reads GHS 0.00.

## Counsellor recognition (SCRUM-473, `RecognitionSeeder`)

Local and testing only. New-rule stars for the **previous month (UTC, relative to the run)** on the six demo
counsellors, made through `AwardCounsellorStarAction` (keyed per month, so running it again adds nothing):
`sarah_johnson` 6, `michael_chen` 5, `emma_williams` 4 and `david_brown` 4 (a tie: same count and same first star),
`lisa_anderson` 3, `james_wilson` 2. With the default cap of 5, the suggestions are the first five (Emma and David
share rank 3).

`sarah_johnson` (`password`) is already recognised for that month by the super admin (`mr_robertamoah`), so her
featuring consent request is pending under "Needs your action" on `/counsellor/dashboard`, and she has a
"You've been recognised as a Counsellor of the month for <Month Year>" notification. Skipped if that month already has
a decision. SCRUM-474: see it at `/administrator/recognition` -- the super admin (`mr_robertamoah`) approves, skips
or adds (`james_wilson`, rank 6, isn't suggested, so he can be added) and sets the star limits; the normal admin
`suspension_demo_normal_admin` sees the same page read-only. See `documentation/features/counsellor-recognition.md`.
Add it to an existing local database with
`docker compose exec -u www-data php php artisan db:seed --class=RecognitionSeeder`.

### The showcase states (SCRUM-476)

The same seeder fills last month's other four places, so the month has **5 of 5 approved**. Each is skipped once that
counsellor has a decision for the month. All passwords are `password`.

| Counsellor | Last month's recognition | Shown on Home and their profile |
|---|---|---|
| `sarah_johnson` | approved, consent **pending** (above) | to signed-in users only |
| `michael_chen` | approved, **accepted** (he answered the consent request) | to everyone, guests included |
| `emma_williams` | approved, **declined** | to Emma only |
| `james_wilson` | added by hand, **accepted**, then an **open report** about him: "[Recognition demo: open report] …", filed by `john_davis` on "Recognition Demo Therapy (reported counsellor)" -- a therapy the seeder adds to `john_davis`'s account (an in-session, free therapy with James) | to nobody, until the report is resolved or dismissed |
| `suspended_counsellor_demo` | **accepted**, but their counsellor role is suspended (SCRUM-359's demo) | to nobody, until the suspension is lifted |

The suspended counsellor's row is written directly, because the service refuses to recognise a suspended counsellor;
it has the same `added` and `consent_accepted` events. The report is made once (found by its "[Recognition demo: open
report]" prefix). To approve someone else for last month on the admin page, skip one of these first.

It also gives this month's new-rule stars, which the super admin's recognition page ranks when this month is picked:
`james_wilson` 5, `lisa_anderson` 4, `david_brown` 3, `michael_chen` 2 (James's open report blocks recognising him).
They used to feed Home's "Leading (current month)" row, removed in SCRUM-483 -- "Counsellors of the month" replaced it.
The stars are backdated a day apart within this month, so the daily caps don't
stop them. On the 1st of a month only the first of each counsellor's stars can be given.

### Her own commission-free period (SCRUM-475)

The same seeder also gives `sarah_johnson` her own commission-free period, linked to that recognition: **the whole of
next month (UTC, relative to the run)**, `[1st of next month 00:00, 1st of the month after 00:00)`, reason "Counsellor
of the month for <Month Year>", created by `mr_robertamoah` through `PlatformFeeWaiverService::createForCounsellor`
(so it has its `created` event, and she has the "No platform commission on your payments for a while" notification).
Skipped once she has any period of her own.

- As `sarah_johnson`: her profile's "Payouts" section and the dashboard's Earnings card show "No platform commission on
  your payments between … and …" once the start is within the 30-day notice horizon (almost always: only on the 1st
  of a 31-day month is next month's start further out). Other counsellors and organisations don't see it.
- As the super admin: `GET /administrator/counsellors/{her counsellor id}/fee-waivers` lists it (upcoming, with
  `recognitionId` and `needsReview: false`) and its history; `POST .../fee-waivers/{id}/delete` deletes it (it is
  upcoming), and the seeder makes it again on the next run.
- SCRUM-477: on `/administrator/recognition` (last month), her row's **Fee waiver** column shows the period's dates
  (GMT) and *upcoming*. As the super admin it also shows the reason and **delete** (two clicks). As the ordinary
  admin `suspension_demo_normal_admin`, just the dates and status. Her row has no "Also waive the platform fee"
  option, since a period is already linked.

### Stars from post interactions (SCRUM-472, `PostInteractionStarSeeder`)

Local and testing only; `DatabaseSeeder` calls it after `RecognitionSeeder`. `lisa_anderson` gets a post published
as a counsellor, starting "[Recognition demo: post] Small routines help on hard days" (near the top of Home's posts
list on a fresh seed). Four demo clients, all with a verified email and the password `password`; the likes and the
comment go through the real `LikeService`/`CommentService`, so the stars are the real rule's:

| Username | Account age | On the post | Star for Lisa |
|---|---|---|---|
| `post_fan_ama` | 30 days | liked and commented | one |
| `post_fan_kofi` | 30 days | liked | one |
| `post_fan_new` | 2 days | liked | none (under the 7-day minimum) |
| `post_fan_esi` | 30 days | nothing yet | qualifies -- use this account to try it out |

Ages are counted from the seed run, so `post_fan_new` qualifies once the seed is 5 days old; Lisa's two stars are
dated the day of the run. The post is found by its prefix and each account by its username, so running it again adds
nothing. Add it to an
existing local database with
`docker compose exec -u www-data php php artisan db:seed --class=PostInteractionStarSeeder`.
See `documentation/features/counsellor-recognition.md`, "Stars from likes and comments".

## Accounts with a non-English display language (SCRUM-486, `LocaleDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it after `PostInteractionStarSeeder`; each account is skipped if it already exists. Adults, email
verified, password `password`.

| Username | Email | Name | Saved display language (`users.locale`) |
|---|---|---|---|
| `locale_twi_demo` | locale.twi.demo@example.com | Kofi Twi | `tw` (Twi) |
| `locale_french_demo` | locale.french.demo@example.com | Claire Français | `fr` (French) |

A saved language only applies where it is enabled: with the default `ENABLED_LOCALES` (English only) both accounts see
English pages and get English emails. Set `ENABLED_LOCALES=en,tw,fr` to see theirs (no real Twi or French lines exist
yet, so the text stays English; `<html lang>`, the `locale` prop and date/number formatting change). Add them to an
existing local database with `docker compose exec -u www-data php php artisan db:seed --class=LocaleDemoSeeder`.
See `documentation/features/multilingual-support.md`.

## Session recording (SCRUM-29/SCRUM-494, `SessionRecordingDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Both accounts are adults with a verified email and the password
`password`.

| Username | Email | Who |
|---|---|---|
| `recording_demo_client` | recording.demo.client@example.com | Recording DemoClient (34), the client of "Recording Demo Therapy". |
| `recording_demo_counsellor` | recording.demo.counsellor@example.com | Dr. Recording DemoCounsellor (42), verified, its counsellor. |

**"Recording Demo Therapy"** is a 1:1, adult, non-anonymous, private therapy with two online sessions:

- **"Recording Demo Session"**: held yesterday 10:00-11:00, its fake video call ended, with **one stored recording**:
  - `available`, provider `fake`, one second long;
  - the provider copy already deleted (`provider_deleted_at`);
  - due for deletion `RECORDING_RETENTION_DAYS` after it was made;
  - both people's agreement recorded through `SessionRecordingConsent::record()`;
  - the file is a copy of `resources/recording/fake-silent.m4a` on the `session_recordings` disk
    (`storage/app/private/session-recordings/{session}/{recording}-….m4a`).
- **"Recording Demo Live Session"**: in progress from seed time until two hours later, for asking, agreeing and
  withdrawing live.

**Recording is off by default.** To see the therapy page's "Session recordings" card and play the recording, set
`VIDEO_PROVIDER=fake` and `RECORDING_ENABLED=true` in `.env.docker`, then run
`docker compose up -d --force-recreate php queue`. "What we hold about you" lists the recording either way.

To add it to an existing local database, or to **reset the demo** after QA, run
`docker compose exec -u www-data php php artisan db:seed --class=SessionRecordingDemoSeeder`. It never adds a second set of
accounts. A stored recording that was deleted, withdrawn, set to be deleted or is past its due date is replaced by a
fresh one in a new "Recording Demo Session" (held yesterday). A missing file is put back. A live session that was
withdrawn in, has used up its asks or is no longer in progress is replaced by a fresh one, and the old one is marked held.
Otherwise a re-run changes nothing.

See `documentation/features/scrum-29-session-recording.md` for the step-by-step QA.

## Session status bar (SCRUM-514, `SessionStatusBarDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`.

| Username | Email | Who |
|---|---|---|
| `status_bar_counsellor` | status.bar.counsellor@example.com | Dr. Status Bar Counsellor (45), verified; counsellor of "Status Bar Demo Therapy", creator and counsellor of "Status Bar Demo Group". |
| `status_bar_client` | status.bar.client@example.com | StatusBar Client (31), the client of "Status Bar Demo Therapy", which is **anonymous**. |
| `status_bar_ama` | status.bar.ama@example.com | Ama StatusBar (29), a member of "Status Bar Demo Group". |
| `status_bar_kofi` | status.bar.kofi@example.com | Kofi StatusBar (29), a member of "Status Bar Demo Group". |
| `status_bar_anon` | status.bar.anon@example.com | Esi StatusBar (29), a member of "Status Bar Demo Group", **anonymous by her own membership**. |

- **"Status Bar Demo Therapy"**: a 1:1, anonymous, private therapy with **"Status Bar Live Session"** -- online, in
  progress, from 10 minutes before seeding to 50 minutes after.
- **"Status Bar Demo Group"**: a private, non-anonymous group (allow anyone off) with **"Status Bar Live Group Session"**
  -- online, in progress, the same window.
- **"Status Bar Later Session"** (SCRUM-518) in "Status Bar Demo Therapy": online, pending, two hours after seeding --
  the counsellor dashboard's Today block shows it with "Open" next to the live sessions' "Join". A re-run moves it to
  two hours from then once it has started. See `documentation/features/counsellor-dashboard-landing-and-today.md`.

To add them to an existing local database, or to **top the live sessions up** after QA (or once their hour is over),
run `docker compose exec -u www-data php php artisan db:seed --class=SessionStatusBarDemoSeeder`. A live session that is
no longer in progress or is past its end is marked held (if it isn't already finished) and a fresh one made; otherwise a
re-run changes nothing. It never adds a second set of accounts.

See `documentation/features/session-status-bar.md` for the QA steps, including how to show the "starts in" and
"running over" states.

## Payment history (SCRUM-530 / SCRUM-534, `PaymentHistoryDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account has a verified email and the password `password`.

| Username | Email | Who |
|---|---|---|
| `payment_history_demo_client` | payment.history.demo.client@example.com | PaymentHistory Client (32), 12 payments over the last year (two pages): paid, failed, not completed (abandoned), pending, refunded, a refund in progress, and one paid by "Payment History Demo Org" -- for therapies (one anonymous), a session and a group. |
| `payment_history_demo_guardian` | payment.history.demo.guardian@example.com | PaymentHistory Guardian (44), active guardian of the two below. |
| `payment_history_demo_ward` | payment.history.demo.ward@example.com | PaymentHistory Ward (15), with three payments (paid, failed, refunded) for an anonymous therapy. |
| `payment_history_demo_adult_ward` | payment.history.demo.adult.ward@example.com | PaymentHistory AdultWard (19), a guardianship left over from their minority, with one payment the guardian can't see. |
| `payment_history_demo_counsellor` | payment.history.demo.counsellor@example.com | Dr. PaymentHistory Counsellor (41), verified; the counsellor of every therapy above. |

Every seeded therapy, session and group is named "Payment History Demo -- private ... name": that text must never show
on a payment page. To add them to an existing local database, run
`docker compose exec -u www-data php php artisan db:seed --class=PaymentHistoryDemoSeeder` (skipped once
`payment_history_demo_client` exists). See `documentation/features/payment-history-pages.md`.

The same accounts cover PDF receipts (SCRUM-531). `payment_history_demo_client` has seven payments with a receipt: two
therapy payments (one refunded), the anonymous therapy's, three session payments (one with a refund in progress) and a
group's. Five have none: two failed, one abandoned, one pending, and the organisation-paid one. `payment_history_demo_ward`
has two with a receipt, which their guardian can't download. No new seed data. See
`documentation/features/payment-receipts.md`.

## Organisation lifecycle (SCRUM-519, `OrganizationLifecycleDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`. Its own organisation, so ending things here never disturbs the "Org Demo Wellness Collective" demos.

| Username | Who |
|---|---|
| `org_lifecycle_owner` | Owner of **"Lifecycle Demo Collective"** (verified, provider and consumer). |
| `org_lifecycle_admin` | A plain (non-owner) admin of the same organisation -- can propose terms and end things too. |
| `org_lifecycle_terms_counsellor` | Dr. Lifecycle TermsCounsellor -- affiliated, **PENDING**, no terms and no negotiation: "set terms" on their row. |
| `org_lifecycle_active_counsellor` | Dr. Lifecycle ActiveCounsellor -- **ACTIVE** on free terms: "end" on their row. |
| `org_lifecycle_member` | An **ACTIVE** member on a retainer: "end" on their row. |
| `org_lifecycle_former_member` | A membership already **ENDED** by the owner ("Moved to another employer."). |
| `org_lifecycle_outsider` | In no organisation: creates one from My Organizations; refused if they try to manage the one above. |

To add them to an existing local database (or restore them after ending things):
`docker compose exec -u www-data php php artisan db:seed --class=OrganizationLifecycleDemoSeeder` -- it adds only what is
missing; it does not re-open a membership or affiliation you ended (end-then-reseed leaves it ended -- re-invite them
instead, which re-opens the same row). See `documentation/features/organisation-lifecycle.md`.

## Counsellor calendar (SCRUM-521, `CalendarDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`.

| Username | Who |
|---|---|
| `calendar_demo_counsellor` | Dr. Calendar Counsellor -- counsels **"Calendar Demo Therapy"** and runs **"Calendar Demo Group"**. Their `/counsellor/calendar` has 8 sessions (times relative to when the seeder ran): tomorrow 09:00, 11:00 (group) and 15:00 (a deliberately long name); in two days 10:00; yesterday 10:00 (held); three days ago 16:00 (group, held); in nine days and in twenty days 10:00 (the last one a group session). |
| `calendar_demo_client` | The client of "Calendar Demo Therapy". |
| `calendar_demo_member` | The one member of "Calendar Demo Group". |

Re-running `docker compose exec -u www-data php php artisan db:seed --class=CalendarDemoSeeder` moves each session back
to those times (found by name, never duplicated). See `documentation/features/calendar-agenda-and-accessibility.md`.

## My sessions and the guardian hub (SCRUM-524, `MySessionsAndGuardianHubDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account has a verified email and the password `password`.
Session times are relative to seeding.

| Username | Who |
|---|---|
| `my_sessions_demo_client` | MySessions Client (30). Client of "My Sessions Demo Therapy" (sessions later today, tomorrow, in two weeks, and a held one yesterday that My sessions doesn't list) and "My Sessions Demo Anonymous Therapy" (in person, in 3 days); member of "My Sessions Demo Group" (in a week). `/my-sessions`. |
| `guardian_hub_demo_guardian` | GuardianHub Guardian (42), guardian of the ward below, with two requests to answer: the ward's date-of-birth change and the asking minor's guardianship request. `/guardian/wards`. |
| `guardian_hub_demo_ward` | GuardianHub Ward (15): client of "Guardian Hub Demo Ward Therapy", member of "Guardian Hub Demo Ward Group". |
| `guardian_hub_demo_asking_minor` | GuardianHub AskingMinor (14), asking `guardian_hub_demo_guardian` to be their guardian. |
| `my_sessions_demo_counsellor` | Dr. My Sessions Counsellor (45), verified; the counsellor of every therapy and group above. |

To add them to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=MySessionsAndGuardianHubDemoSeeder` (skipped once
`my_sessions_demo_client` exists). See `documentation/features/my-sessions-and-guardian-hub.md`.

## Admin organisation page and rejection reasons (SCRUM-526, `AdminOrganizationDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`. Review them as the super admin (`mr_robertamoah`) at `/administrator/organizations`.

| Username | Who |
|---|---|
| `org_review_owner` | Owner of **"Reject Demo Organisation"** (unverified, provider) with a **PENDING** verification request (legal name "Reject Demo Organisation Ltd", REG-REJECT-526). Reject it with a reason, then sign in as this account: the bell, their Requests list and Mailpit show the reason. |
| `org_review_admin` | A plain admin of the same organisation -- told about a rejection too. |
| `org_review_rejected_owner` | Owner of **"Rejected Demo Organisation"** (unverified, consumer), whose request was already **REJECTED** by the super admin with a reason ("The registration number REG-REJECTED-526 is not in the companies registry..."). |

The admin area demo's "Verify Demo Organisation" (owner `admin_area_org_owner`) is waiting too: approve that one. To add
them to an existing local database: `docker compose exec -u www-data php php artisan db:seed --class=AdminOrganizationDemoSeeder`
(adds only what is missing). See `documentation/features/admin-organisation-page.md`.

## Organisation reconciliation: filters, refunds, totals and exports (SCRUM-533, `OrganizationReconciliationDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`. The organisation is **"Reconciliation Demo Collective"**; open its reconciliation page from My Organizations
(Organizations I Administer, open dashboard, then "billing reconciliation") or at `/organizations/{id}/reconciliation`.

| Username | Who |
|---|---|
| `org_recon_demo_owner` | Owner of "Reconciliation Demo Collective": the page, the filters, the CSVs and the invoice PDFs. |
| `org_recon_demo_admin` | A plain admin of the same organisation: the same access. |
| `org_recon_demo_member` | A plain member (also `org_recon_demo_member_three`): refused the page, the CSVs and the PDFs. Hasn't consented to be named, so their rows say "Member". |
| `org_recon_demo_member_two` | A plain member (refused the same way) who **consented** to the Collective seeing their name (SCRUM-535): their rows say "Recon Member2" on the page, CSVs and PDFs -- except their charge for an anonymous therapy, which says "Member". Their consent checkbox is ticked under My Organizations -> My Memberships. |
| `org_recon_demo_other_owner` | Owner of "Reconciliation Demo Other Org": refused the Collective's page and exports. |
| `org_recon_demo_counsellor_ama` / `org_recon_demo_counsellor_kofi` | Dr. Recon Ama and Dr. Recon Kofi, the counsellors on every row (the counsellor filter's two options). |

What's on the page: 13 pay-per-use charges over five months (two pages) -- paid, pending, failed, abandoned, one in USD,
one (member two's, 4 days ago) for an anonymous therapy (`ANONYMOUS_THERAPY_NAME`);
one refunded with the counsellor's share reversed, one refunded after the counsellor was paid ("A counsellor's share could not be reversed automatically"),
one refund in progress. Four retainer invoices: settled two months ago (three members), settled last month and refunded
(shares reversed), failed three months ago, open this month. Totals show GHS and USD. Every therapy and session carries a
private name (`OrganizationReconciliationDemoSeeder::THERAPY_NAME` / `SESSION_NAME`) that must never appear.

To add them to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=OrganizationReconciliationDemoSeeder` (skipped once
`org_recon_demo_owner` exists, except the SCRUM-535 consent, the anonymous charge and the rows' `member_anonymous`
snapshots, added if missing -- run `migrate` first). See
`documentation/features/org-reconciliation-exports.md` and `documentation/features/member-naming-consent.md`.

## Counsellor earnings and payouts history (SCRUM-532, `CounsellorEarningHistoryDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`.

| Username | Email | Who |
|---|---|---|
| `earnings_history_demo_counsellor` | earnings.history.demo.counsellor@example.com | Dr. EarningsHistory Counsellor (39), verified, with a GHS Mobile Money payout destination. 14 earnings over the last year (two pages): 6 paid out in two succeeded payouts (one from a group, one from an anonymous client, one commission-free), 2 being paid out in a processing payout, 1 back to pending after a failed payout, 4 more pending (2 in GHS, one paid by "Earnings History Demo Org"; 2 in USD). Pending balances: GHS 378.00 (3 earnings, withdrawable) and USD 72.00 (2 earnings, not withdrawable to a GHS destination), and 1 reversed after the organisation's refund. Four payouts: succeeded x2, failed, processing. |
| `earnings_history_demo_client` | earnings.history.demo.client@example.com | EarningsHistory Client (30), the named client of most of the therapies above and a member of the group. |
| `earnings_history_demo_anon_client` | earnings.history.demo.anon.client@example.com | EarningsHistory AnonClient (27), whose therapy is anonymous. Never named on an earning. |

Every seeded therapy and group is named "Earnings History Demo -- private ... name": that text must never show on the
earnings page or in its CSV. To add them to an existing local database, run
`docker compose exec -u www-data php php artisan db:seed --class=CounsellorEarningHistoryDemoSeeder` (skipped once
`earnings_history_demo_counsellor` exists). See `documentation/features/counsellor-earnings-history.md`.

## Revenue-share terms (SCRUM-541, `RevenueShareTermsDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`.

| Username | Who |
|---|---|
| `revshare_demo_owner` | Owner of **"Revenue Share Demo Clinic"** (verified, provider). Its terms dialog offers the share field. |
| `revshare_demo_agreed_counsellor` | Dr. RevShare Agreed -- **ACTIVE** with the clinic on free terms with a **15%** share ("Organization's share: 15%" on My Organizations). Also **ACTIVE** with the second clinic below, on free terms with no share. |
| `revshare_demo_pending_counsellor` | Dr. RevShare Pending -- affiliated, **PENDING**, with the organisation's proposal waiting on them: GHS 5,000.00 fixed plus a **12.5%** share. Accept, reject or counter it from My Organizations. |
| `revshare_demo_new_counsellor` | Dr. RevShare New -- affiliated, **PENDING**, no terms and no negotiation: "set terms" with a share on their row. |
| `revshare_demo_other_owner` | Owner of **"Revenue Share Demo Second Clinic"** (verified, provider). Proposing a share for Dr. RevShare Agreed is refused ("A revenue share can't be agreed for this counsellor right now." -- they already share with the first clinic); terms without a share go through. |
| `revshare_demo_unverified_owner` | Owner of **"Revenue Share Demo Unverified Clinic"** (provider, **not verified**) -- no share field anywhere (it can't take a share). |

To add them to an existing local database (after `migrate`, which adds `revenue_share_bps`):
`docker compose exec -u www-data php php artisan db:seed --class=RevenueShareTermsDemoSeeder` -- it adds only what is
missing; it does not re-open a proposal you answered. See `documentation/features/revenue-share-terms.md`.

## Revenue share split at earning time (SCRUM-542, `OrganizationRevenueShareSplitDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`. The earnings are made by the real `GenerateCounsellorEarningsAction` with the split switched on **for this
seeder only**, so they are split whatever `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` says. Figures assume the default 10%
platform fee and no commission-free period running when it was seeded.

| Username | Who |
|---|---|
| `revshare_split_demo_owner` | Owner of **"Revenue Share Split Demo Clinic"** (verified, provider). |
| `revshare_split_demo_counsellor` | Dr. RevShareSplit Counsellor -- **ACTIVE** with the clinic on free terms with a **20%** share (in effect from a month before seeding). Three earnings, all from the client's own card: **GHS 150.00** for a therapy (fee 15.00, clinic 27.00, net 108.00, pending), **GHS 80.00** for a session (fee 8.00, clinic 14.40, net 57.60, pending) and **GHS 100.00** refunded (fee 10.00, clinic 18.00, net 72.00, **reversed**). Available balance GHS 165.60 (no payout destination). |
| `revshare_split_demo_client` | RevShareSplit Client -- paid all three, from "Revenue Share Split Demo Therapy". |

The clinic has three `organization_earnings` rows: GHS 27.00 and GHS 14.40 **PENDING**, and the refunded payment's
GHS 18.00 **REVERSED** with a `REFUND_RECONCILIATION` history row (SCRUM-543 -- a refund reverses the organisation's
share too; see `documentation/features/refund-reverses-organization-earnings.md`). A database seeded before SCRUM-543
still has that share PENDING: re-seed from scratch to see it reversed. To add them to an existing local database (after
`migrate`): `docker compose exec -u www-data php php artisan db:seed --class=OrganizationRevenueShareSplitDemoSeeder`
(skipped once `revshare_split_demo_counsellor` exists). See `documentation/features/organization-revenue-share-split.md`.
With `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`, the counsellor's profile and the therapy's Payment section say
"Practises with Revenue Share Split Demo Clinic" (SCRUM-547 -- `documentation/features/practises-with-organisation.md`).

## Organisation payout accounts (SCRUM-544, `OrganizationPayoutAccountDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`. The section only shows while `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`. Account rows are inserted
directly (no Paystack call); the reviews are by the super admin. Each clinic has an accepted verification request whose
`legalName` the admin review shows as the verified legal name.

| Username | Who |
|---|---|
| `orgpayout_demo_owner` | Owner of the four verified provider clinics below. |
| `orgpayout_demo_admin` | ADMIN (not an owner) of **"Payout Account Demo Clinic -- Pending"**: sees the account, can't change it, no tax number. |

| Organisation | Payout account |
|---|---|
| "Payout Account Demo Clinic -- New" | None yet -- add one. |
| "Payout Account Demo Clinic -- Pending" | GCB Bank `**** 4821`, **PENDING_REVIEW**, account name = the legal name, TIN `C0012345678` (shown as `**** 5678` to platform admins). Listed on `/administrator/payouts`. |
| "Payout Account Demo Clinic -- Approved" | MTN Mobile Money `**** 3907`, **APPROVED** an hour before seeding, usable 72 hours after that. |
| "Payout Account Demo Clinic -- Rejected" | GCB Bank `**** 1150`, account name "Kwame Mensah", **REJECTED** with a reason. |

Each has its events in `organization_payout_account_events`. To add them to an existing local database (after
`migrate`): `docker compose exec -u www-data php php artisan db:seed --class=OrganizationPayoutAccountDemoSeeder` (skipped
once `orgpayout_demo_owner` exists). See `documentation/features/organization-payout-account.md`.

## Organisation payouts (SCRUM-545, `OrganizationPayoutDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`. The Payouts sections only show while `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`. Rows are inserted
directly (no Paystack call). Every share is 20% of a GHS payment by `orgpayouts_demo_client`'s own card, after a 10% fee.

| Username | Who |
|---|---|
| `orgpayouts_demo_owner` | Owner of both verified provider clinics below -- can withdraw. |
| `orgpayouts_demo_admin` | ADMIN (not an owner) of **"Organisation Payouts Demo Clinic -- Ready"**: sees the Payouts section, no Withdraw. |
| `orgpayouts_demo_counsellor` | Counsellor at the Ready clinic (ACTIVE, free terms with a 20% share). |
| `orgpayouts_demo_counsellor2` | Counsellor at the Waiting clinic (same terms). |
| `orgpayouts_demo_client` | The client who paid. |

| Organisation | Payout account | Shares |
|---|---|---|
| "Organisation Payouts Demo Clinic -- Ready" | GCB Bank, GHS, **APPROVED** and past its wait. | GHS 27.00 + GHS 36.00 PENDING (**GHS 63.00 available**, above the GHS 50.00 minimum); GHS 18.00 PENDING whose payment has a refund in progress (never claimable); GHS 45.00 + GHS 27.00 PAID_OUT by a **SUCCEEDED** payout of GHS 72.00 a week ago. |
| "Organisation Payouts Demo Clinic -- Waiting" | GCB Bank, GHS, **APPROVED** an hour before seeding -- still inside its wait, so payouts are held. | GHS 54.00 PENDING. |

There is no Paystack key in development, so withdrawing from the Ready clinic makes a payout that **fails**, and its two
shares go back to PENDING (GHS 63.00 available again) -- the failure path is the expected result locally (SCRUM-553: up
to two platform administrators are also emailed "An organisation payout failed", visible in Mailpit). To add them to
an existing local database (after `migrate`): `docker compose exec -u www-data php php artisan db:seed
--class=OrganizationPayoutDemoSeeder` (skipped once `orgpayouts_demo_owner` exists). See
`documentation/features/organization-payouts.md`.

## Organisation identity hardening (SCRUM-553, `OrganizationIdentityHardeningDemoSeeder`)

Local and testing only. `DatabaseSeeder` calls it after the organisation payouts seeder. Every account is an adult with
a verified email and the password `password`. Payout sections only show while
`PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`. Rows are inserted directly, with no Paystack call. Each organisation is a
verified provider with an accepted verification request that carries its legal name.

| Username | Who |
|---|---|
| `orgidentity_demo_owner` | Owner of the three organisations below. |
| `orgidentity_demo_admin` | ADMIN (not an owner) of all three. Can't change the legal name or registration number. |
| `orgidentity_demo_removed` | Was an ADMIN of the Roster organisation and was removed at seeding time. |
| `orgidentity_demo_counsellor` | Counsellor whose payout account (GCB Bank `**** 5531`) is the same account as the Shared organisation's. |

| Organisation | Payout account | What it shows |
|---|---|---|
| "Identity Demo Organisation -- Roster" | GCB Bank `**** 7710`, **PENDING_REVIEW** | On `/administrator/payouts?tab=accounts`, Checks lists the removal (in red) and the "added" lines. Approval is refused, and the owner can't change the account, until 72 hours after seeding. |
| "Identity Demo Organisation -- Shared" | GCB Bank `**** 5531`, **PENDING_REVIEW** | Checks shows "also used by 1 counsellor". |
| "Identity Demo Organisation -- Approved" | GCB Bank `**** 2044`, **APPROVED** and usable | Change the legal name as the owner, or remove `orgidentity_demo_admin`, and the account goes back to review. Change the contact email as the admin to see the contact-email notice. |

To add these to an existing local database (after `migrate`):
`docker compose exec -u www-data php php artisan db:seed --class=OrganizationIdentityHardeningDemoSeeder`. It is skipped
once `orgidentity_demo_owner` exists. See `documentation/features/organisation-identity-hardening.md`.

## Organisation revenue page (SCRUM-546, `OrganizationRevenuePageDemoSeeder`)

Local and testing only. `DatabaseSeeder` calls it after the identity hardening seeder. Every account is an adult with a
verified email and the password `password`. The page only shows while `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`.
Rows are inserted directly, with no Paystack call. Every share is of a GHS payment after a 10% fee.

| Username | Who |
|---|---|
| `orgrevenue_demo_owner` | Owner of **"Organisation Revenue Demo Organisation"** (verified provider; approved GHS account long past its wait). |
| `orgrevenue_demo_admin` | ADMIN (not an owner) of it. Sees the revenue page too. |
| `orgrevenue_demo_counsellor` | "Dr. OrgRevenue Ama", ACTIVE there with a 20% share. Not an admin, so refused. |
| `orgrevenue_demo_counsellor2` | "Dr. OrgRevenue Kofi", ACTIVE there with a 15% share. |
| `orgrevenue_demo_client` | Paid Ama for a named therapy. |
| `orgrevenue_demo_anon_client` | Paid Kofi for an **anonymous** therapy ("Organisation Revenue Demo Private Therapy"). |

What it holds:

- Ama: two payments a month (GHS 200.00 and 150.00) for the last 14 months.
- Kofi: one GHS 300.00 payment a month for the last 8 months, plus one this month that was refunded (its share
  REVERSED, with a SUCCESS refund).
- Shares from two or more months ago were paid by a SUCCEEDED payout early the next month (12 payouts). Last month's
  and this month's are PENDING: **GHS 207.00 available**. Paid out: GHS 999.00. Reversed: GHS 40.50.
- Two FAILED payouts: one "Not sent" because billing was suspended at the time, and one with a seeded Paystack reason
  (never shown on the page).
- The Earnings list has 23 monthly rows (20 + 3 over two pages). The Payouts list has 14 rows.

To add them to an existing local database (after `migrate`): `docker compose exec -u www-data php php artisan db:seed
--class=OrganizationRevenuePageDemoSeeder` (skipped once `orgrevenue_demo_owner` exists). See
`documentation/features/organisation-revenue-page.md`.

## Admin list paging and filters (SCRUM-554, `AdminListPagingDemoSeeder`)

Local and testing only; `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the password
`password`. It exists so that **every list on Admin → Payouts and Admin → Refund requests has a second page** (21-24 rows
each); log in as the super admin (`mr_robertamoah`) to see them. Rows are inserted directly (no Paystack call).

| Username | Who |
|---|---|
| `listpaging_demo_owner` | Owner of "List Paging Demo Clinic 01" .. "21" (verified providers). |
| `listpaging_demo_counsellor` | "Dr. ListPaging Counsellor" -- the counsellor whose 24 payouts fill the payout history. |
| `listpaging_demo_client` | "ListPaging Client" -- asked for the 22 refunds waiting and owns the 22 failed refunds. |

| List | Seeded rows |
|---|---|
| Payout history | 24 payouts of Dr. ListPaging Counsellor, one every two days back from seeding: 18 SUCCEEDED, 3 FAILED ("Seeded failure"), 3 PROCESSING. |
| Commission-free periods | 22 platform-wide periods of 3 days, a week apart, from 6 Jan 2020 -- all ended, 2 "cancelled" (ended early). |
| Organisation payout accounts | 21 waiting for review, one per "List Paging Demo Clinic NN". *(revenue share on)* |
| Organisations to pay out | The same 21 clinics, each with a GHS 18.00 share waiting (held: their accounts aren't approved). *(revenue share on)* |
| Organisation payout history | 22 payouts of "List Paging Demo Clinic 01", one every two days back, mixed SUCCEEDED/FAILED/PROCESSING. *(revenue share on)* |
| Refund requests waiting | 22 from ListPaging Client, asked one a day over the 22 days before seeding. |
| Failed refunds | 22 of ListPaging Client's, failed one every two days over the 44 days before seeding. |

The rows marked *(revenue share on)* only show while `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`. They also raise
the admin overview's counts (refunds waiting, failed refunds, failed payouts). To add them to an existing local database
(after `migrate`): `docker compose exec -u www-data php php artisan db:seed --class=AdminListPagingDemoSeeder` (skipped once
`listpaging_demo_owner` exists). See `documentation/features/admin-list-paging-and-filters.md`.

### SCRUM-555: the rest of the admin lists

The same seeder also gives **every other paged admin list a second page**. This part has its own guard, so it runs on a
database that already has the SCRUM-554 rows too: it's skipped once `listpaging_demo_minor` exists. Same command.

| Username | Who |
|---|---|
| `listpaging_demo_minor` | "ListPaging Minor", 15. Has the 22 ended safeguarding exceptions. No therapy, so never "paused". |

| List (page) | Seeded rows |
|---|---|
| Counsellors | 44 new counsellor profiles: "ListPaging Unverified 01".."22" (never verified) and "ListPaging Renewal 01".."22" (verified, ending in 11-19 days). Accounts are "ListPaging Counsellor", password `password`. |
| Counsellor verification -- requests | 22 pending requests, one from each "ListPaging Unverified NN", sent one a day over the 22 days before seeding. |
| Counsellor verification -- renewals | The 22 "ListPaging Renewal NN" (ending soon). |
| Therapies | 22 "List Paging Therapy 01".."22" of ListPaging Client with Dr. ListPaging Counsellor: free, private, half ended and half in session. |
| Reports | 22 resolved reports by ListPaging Client about those therapies, one every two days over the 44 days before seeding. Pick the "resolved" status. |
| Suspensions | 22 lifted counsellor-role suspensions of ListPaging Client (applied by the first super administrator). The account isn't suspended now. |
| Safety alerts | 22 resolved flags on those therapies (mixed urgency), one every two days back. Pick "Resolved". Needs `SAFETY_FLAGS_ENABLED=true` (on in `.env.docker`). |
| Urgent help -- earlier requests | 22 ended or expired requests of ListPaging Client, one every two days back (all more than a day old). |
| Safeguarding exceptions | 22 ended exceptions for `listpaging_demo_minor`. |
| Testimonials | 22 by ListPaging Client, a third shown on the site. |
| How-tos | 22 "List Paging How-to 01".."22" on the Home page. |
| Read log | 22 reads of those therapies by the first super administrator, at seeding time. |
| Recognition -- history | Last month: Dr. ListPaging Counsellor's recognition (skipped), with 22 history entries. |
| Organisation billing | 21 "List Paging Demo Clinic Billing 01".."21", billing-suspended. |

Users, Organisations and Requests to resolve already have more than 20 rows with the rest of the seed. These rows raise a
few overview counts (verification requests waiting, renewals due). The 22 renewals can get re-verification reminder
emails from the scheduler, and Mailpit catches those.

## Who confirms a session's start and end (SCRUM-539, `SessionSideDemoSeeder`)

Local and testing only. Every account is an adult with a verified email and the password `password`. Two groups run by the
same counsellor with the same three members, because a group page shows one active session at a time.

| Username | Who |
|---|---|
| `sessionside_demo_counsellor` | "Dr. SessionSide Counsellor" -- created and runs both groups (through `addedby` only, not in the counsellors link table, as for a group made in the app). |
| `sessionside_demo_ama` | Ama SessionSide -- a named member of both. |
| `sessionside_demo_kofi` | Kofi SessionSide -- a named member of both. |
| `sessionside_demo_esi` | Esi SessionSide -- an anonymous member of both (others see only the masked label). |

| Group | Session |
|---|---|
| "Session Side Demo Group -- Starting" | "Session Side Starting Session": online, PENDING, from 5 minutes before seeding to 55 after. A member starts it; only the counsellor is offered to confirm. |
| "Session Side Demo Group -- Ending" | "Session Side Ending Session": online, IN_SESSION, its end 10 minutes before seeding. A member ends it; only the counsellor is offered to confirm. |

Running it again resets both sessions: their status and times, and nobody recorded as having asked. A session already
held, failed or abandoned is left as it is and a fresh one is made. Run it with
`docker compose exec -u www-data php php artisan db:seed --class=SessionSideDemoSeeder`. See
`documentation/features/session-confirmation-and-stuck-refunds.md`.

## Stuck refund alerts (SCRUM-549, `StuckRefundDemoSeeder`)

Local and testing only. Every account is an adult with a verified email and the password `password`. Rows are inserted
directly, and nothing calls Paystack.

| Username | Who |
|---|---|
| `stuckrefund_demo_client` | "StuckRefund Client" -- paid twice for "Stuck Refund Demo Therapy"; asked for both refunds. |
| `stuckrefund_demo_counsellor` | "Dr. StuckRefund Counsellor" -- both payments' earnings (PENDING) are held by the refunds. |

| Refund (reference) | State |
|---|---|
| `stuckrefund_demo_refund_stuck` | GHS 120.00, PROCESSING, approved 5 days ago, no Paystack refund id: `php artisan payments:alert-stuck-refunds` alerts the platform admins (once). |
| `stuckrefund_demo_refund_recent` | GHS 80.00, PENDING, approved 1 day ago: under the 3-day threshold, left alone. |

On a fresh full seed the command alerts **3** refunds: this PROCESSING one, `PaymentHistoryDemoSeeder`'s PROCESSING refund
(3 months old) and `OrganizationReconciliationDemoSeeder`'s PROCESSING refund (4 weeks old). None has a Paystack refund id,
so nothing calls Paystack. On an older local database, the PENDING one here and `OrganizationPayoutDemoSeeder`'s PENDING
refund pass the threshold after 2 and 3 days, so the count grows. The alerts go to platform admins other than the
requester/payer. Running the seeder again puts
both demo refunds back as listed, never alerted: `docker compose exec -u www-data php php artisan db:seed
--class=StuckRefundDemoSeeder`. See `documentation/features/session-confirmation-and-stuck-refunds.md`.

## Session undo guards and the revenue-share cooldown (SCRUM-556 / SCRUM-551, `SessionAndRevenueShareGuardsDemoSeeder`)

Local and testing only. Every account is an adult with a verified email and the password `password`. Each 1:1 therapy
has one session, because a therapy page shows one active session at a time.

| Username | Who |
|---|---|
| `guards_demo_client` | Gina Guards -- the client of the three therapies below. |
| `guards_demo_counsellor` | "Dr. Guards Counsellor" -- counsellor of "Running Past End" and "Waiting To End". |
| `guards_demo_suspended_counsellor` | "Dr. Guards Suspended" -- counsellor role suspended for 30 days (from a seeded report by the client); counsellor of "Suspended Counsellor". |
| `guards_demo_org_owner` | Owner of "Guards Demo Provider Organisation" (verified provider). Dr. Guards Share turned its 10% share down 2 days before seeding, so it can't offer them a share for 12 more days. |
| `guards_demo_org2_owner` | Owner of "Guards Demo Second Provider Organisation" (verified provider) -- can offer Dr. Guards Share a share now. |
| `guards_demo_share_counsellor` | "Dr. Guards Share" -- ACTIVE with both organisations on free terms, no share. |

| Therapy | Session |
|---|---|
| "Guards Demo Therapy -- Running Past End" | Online, IN_SESSION, its end 10 minutes before seeding: no Abandon for the client or counsellor, only End session. |
| "Guards Demo Therapy -- Waiting To End" | Online, HELD_CONFIRMATION (ended by the counsellor), past its end: the client can only confirm the end. |
| "Guards Demo Therapy -- Suspended Counsellor" | Online, HELD_CONFIRMATION (ended by the suspended counsellor), past its end: nobody can end it; an administrator closes it from the session card's "Actions" -> "Close session". |

Running it again resets the three sessions (status, times, who asked), moves the turned-down share offer back to 2 days
ago, and closes any pending offer on Dr. Guards Share's two affiliations. Run it with
`docker compose exec -u www-data php php artisan db:seed --class=SessionAndRevenueShareGuardsDemoSeeder`. See
`documentation/features/session-and-revenue-share-guards.md`.

## Simulated payments (SCRUM-570 / SCRUM-561, `SimulatedPaymentsDemoSeeder`)

**Local and CI only -- never on the February test server** (the user, 2026-12-30: that server gets no demo seeding, only
an administrator from the admin bootstrap, SCRUM-572; testers make their own accounts). `DatabaseSeeder` calls it last. Every account is an adult with a verified email and the
password `password`. Every money row is **simulated** (`is_simulated = true`), made by the app's own actions with the
switch (`PAYMENTS_SIMULATED`) turned on for the seeder only, so the data is there whether or not the switch is on
locally. Nothing calls Paystack, and no email is sent while seeding. Amounts assume the default 10% platform fee. The
organisation's revenue and payout pages need `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`.

| Username | Who |
|---|---|
| `simpay_demo_client` | "SimPay Client" -- four therapies with Dr. SimPay Counsellor, all started while simulated (they stay free after the switch goes off). |
| `simpay_demo_counsellor` | "Dr. SimPay Counsellor" -- simulated payout destination, usable at once. |
| `simpay_demo_org_owner` | Owner of **"Simulated Payments Demo Organisation"** (verified, provider and consumer). |
| `simpay_demo_org_counsellor` | "Dr. SimPay OrgCounsellor" -- ACTIVE at the organisation, GHS 50.00 fixed terms with a 20% revenue share. |
| `simpay_demo_org_client` | Pays Dr. SimPay OrgCounsellor personally, per session (GHS 200). |
| `simpay_demo_org_member` | On the organisation's retainer. |

| Record | State |
|---|---|
| "Simulated Payments Demo -- Paid Therapy" | GHS 150, paid (simulated), already started: access granted. |
| "Simulated Payments Demo -- To Pay" | GHS 120, not paid: shows "GHS 120.00, free during testing" and **Continue**. |
| "Simulated Payments Demo -- Refund Requested" | GHS 100, paid (simulated), with a refund request **pending admin review** (Admin -> Refund requests, Simulated section). |
| "Simulated Payments Demo -- Earlier Therapy" | GHS 150, paid two weeks ago; its earning went out in Dr. SimPay Counsellor's simulated payout (GHS 135.00, or GHS 150.00 if that date fell in the seeded fee-free period; "Simulated: not sent"). |
| Dr. SimPay Counsellor's balance | **GHS 225.00** simulated, ready to withdraw (GHS 135.00 + GHS 90.00). |
| The organisation's payout account and card | A simulated payout account approved three weeks ago (usable), and a simulated card. |
| The organisation's revenue share | Four GHS 200 sessions paid by `simpay_demo_org_client`, GHS 36.00 share each: two paid out two weeks ago (simulated organisation payout of GHS 72.00), two **pending: GHS 72.00 ready to withdraw**. |
| The organisation's invoices | "Simulated Payments Demo -- Retainer Therapy" (`simpay_demo_org_member`): last month's simulated invoice **SETTLED** ("nothing to pay"), this month's **OPEN**. |

The admin overview, Payouts (Simulated tab), Refund requests and Organisation billing pages each show these in their
"Simulated" section. The payout account's approval is attributed to the first super administrator that isn't suspended
(`mr_robertamoah` on a full seed). To add them to an existing local database (after `migrate`; needs an administrator, such as the
super administrator above): `docker compose exec -u www-data php php artisan db:seed --class=SimulatedPaymentsDemoSeeder`
(skipped once `simpay_demo_client` exists). See `documentation/features/scrum-561-payments-off-switch.md`.

## A guardian pays for their ward (SCRUM-623 / SCRUM-593, `GuardianPaysForWardDemoSeeder`)

Local and CI only, like the simulated payments demo above (called right after it). Password `password`. Every therapy
and group here was marked as started while payments were simulated, so paying for them is simulated whether or not
`PAYMENTS_SIMULATED` is on. The organisation-covered ward needs `ORGANIZATIONS_ENABLED=true`. No email is sent while
seeding.

| Username | Who |
|---|---|
| `guardpay_demo_guardian` | Adwoa GuardPay (44), an active guardian of both wards below. `/guardian/wards` shows "Pay for Kojo" (four cards) and "Pay for Efua" ("Nothing to pay for right now."). |
| `guardpay_demo_ward` | Kojo GuardPay (15), with Dr. GuardPay Counsellor. |
| `guardpay_demo_covered_ward` | Efua GuardPay (14), on "Guardian Pays Demo Organisation"'s retainer. |
| `guardpay_demo_counsellor` | Dr. GuardPay Counsellor, Kojo's counsellor in everything below. |
| `guardpay_demo_org_counsellor` | Dr. GuardPay OrgCounsellor, ACTIVE at the organisation (GHS 50.00 fixed terms). Efua's counsellor. |
| `guardpay_demo_org_owner` | Owner of "Guardian Pays Demo Organisation" (verified, provider and consumer). |

| Record | State |
|---|---|
| "Guardian Pays Demo -- 1:1 To Pay" | Kojo's 1:1, GHS 120 for the whole therapy, not paid: a card on the guardian's hub. |
| "Guardian Pays Demo -- Ask a Guardian" | Kojo's 1:1, GHS 60, not paid and **not simulated** (SCRUM-624): Kojo is sent to the home page's payment banner for it, which has "Ask a guardian to pay"; Adwoa gets the notice and a card on the hub. Paying for it goes to the real (test) checkout unless `PAYMENTS_SIMULATED=true`. |
| "Guardian Pays Demo -- Members-only Group" | A private group the counsellor made, Kojo a member, GHS 80 a place, not paid: a card titled with the group's name. The guardian can't open the group (its name only, no link). |
| "Guardian Pays Demo -- Per-session Group" | Kojo a member, GHS 40 a session. Its online session in three days is not paid: a card. |
| "Guardian Pays Demo -- Paid By Guardian" | Kojo's 1:1, GHS 100, paid by the guardian (simulated): "Paid by your guardian Adwoa GuardPay" on Kojo's `/payments`, "For Kojo GuardPay" with a receipt and **Request a refund** on the guardian's. |
| "Guardian Pays Demo -- Refund Requested" | Kojo's 1:1, GHS 90, paid by the guardian (simulated), with the guardian's refund request pending ("Refund requested: waiting for an administrator's review." on their `/payments`): Admin -> Refund requests, Simulated section, "Paid for Kojo GuardPay's place". |
| "Guardian Pays Demo -- Organisation-covered Therapy" | Efua's 1:1 with Dr. GuardPay OrgCounsellor, GHS 150, covered by the organisation's retainer: nothing to pay. With organisations switched off it becomes a card. |

On `/payments` these rows are titled by what was paid for ("Therapy with Dr. GuardPay Counsellor"), never by the
therapy's own name: tell the two paid ones apart by amount (GHS 100.00 and GHS 90.00).

To add them to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=GuardianPaysForWardDemoSeeder` (skipped once
`guardpay_demo_guardian` exists). See `documentation/features/guardian-pays-for-ward.md`.

## Account setup log (SCRUM-578 / SCRUM-573, `AccountSetupLogDemoSeeder`)

Local and CI only, never on a server. `DatabaseSeeder` calls it last, after the suspension demo that creates
`suspension_demo_admin`. Every account is an adult with a verified email and the password `password`, except the
child. These are ordinary accounts with no pending invite. The log rows were inserted directly, as if
`suspension_demo_admin` (a super administrator) had used the account-setup tools. The log is append-only, so the
rows can't be changed or removed.

| Username | Who |
|---|---|
| `accountsetup_demo_user` | Abena Setup: "Account created" 5 days ago and "Invite sent again" 4 days ago. |
| `accountsetup_demo_counsellor` | Yaw Setup, "Dr. AccountSetup Counsellor": verified 3 days ago ("Counsellor profile created" and "Counsellor verified" rows, with a reason). |
| `accountsetup_demo_guardian` | Efua Setup: guardian of the child below, linked by `suspension_demo_admin`. |
| `accountsetup_demo_child` | Kwesi Setup, 14, with a verified date of birth: "Guardian linked" 2 days ago (date of birth none → the date, a long reason to try "Show all"). |

To see them, sign in as `suspension_demo_admin` (or any super administrator) and open Admin -> People -> Account setup
log (`/administrator/account-setup-log`). `suspension_demo_normal_admin` gets a 403 there. To add them to an existing
local database (it needs `suspension_demo_admin`, and is skipped once `accountsetup_demo_user` exists):
`docker compose exec -u www-data php php artisan db:seed --class=AccountSetupLogDemoSeeder`. See
`documentation/features/scrum-573-admin-account-setup.md`.

## Support inbox (SCRUM-584 / SCRUM-560, `SupportInboxDemoSeeder`)

Local and CI (testing) only, never on a server. `DatabaseSeeder` calls it last, after the accounts it uses. Four "Contact us"
messages for the support inbox. The replies below were written by the seeder, so no email or in-app notice went out.

| Message | Sender | State |
|---|---|---|
| "Problem using TalkTherapy" (`HELP`): can't sign in | Guest "Ama Support Guest" (`ama.support.guest@example.com`) | **Open**, 2 hours old. It is first in the inbox because open `HELP` messages come first. |
| A general question about moving a session | `video_call_demo_client` (password `password`) | **Open**, a day old, about their "Video Call Demo Therapy". |
| A suggestion about reminders | `dobchange_demo_no_guardian` (password `password`) | **Handled** 3 days ago by the first verified administrator (`mr_robertamoah` on a full seed), with one reply in its history. |
| A sponsorship enquiry | Guest "Kofi Old Sponsor" (`old.sponsor.guest@example.com`, "Old Sponsor Ltd") | **Handled 400 days ago**, with a reply. This is past the 365-day retention, so the next daily `prune-contact-messages` run deletes it, with its history. |

To see them, sign in as any administrator (`mr_robertamoah`, password: the value of `SUPER_PASSWORD` in `.env.docker`) and open
Admin -> Support messages (`/administrator/support-messages`). Run it again and nothing changes (each message is found
by its sender and text), except that the 400-day-old message is made again once the prune has deleted it. A message whose account is missing is skipped, and so are the two handled ones when there is no
administrator. To add them to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=SupportInboxDemoSeeder`. See
`documentation/features/support-inbox-and-help-center.md`.

## Administrators as clients and session end confirmation (SCRUM-587 / SCRUM-558, `AdminClientAndSessionEndDemoSeeder`)

Local and CI (testing) only, never on a server. `DatabaseSeeder` calls it after `SupportInboxDemoSeeder`, once the
accounts it uses exist. Passwords: `password`. It writes the rows directly, so no email or in-app notice goes out while
seeding.

**SCRUM-587: an administrator who is a client.**

| Account or record | What it is |
|---|---|
| `suspension_demo_normal_admin` (normal administrator, already seeded) | Client of **"Admin Client Demo Therapy"** (1:1, free, active). They can't see or decide its review, or act on its counsellor in the admin area. |
| `admin_client_demo_counsellor` (Dr. Abena AdminClient, made here, verified) | Their counsellor. Locked for that administrator while the therapy is active. |
| "Admin Client Demo: held session" | Held a week ago. |
| "Admin Client Demo: disputed end" | Waiting for its end (asked for by the counsellor 80 hours ago), with an **open review** raised by the administrator as the client. It is never confirmed automatically while that is open. |
| `suspension_demo_admin` (super administrator, already seeded) | Uninvolved: sees and decides that review. |

**SCRUM-558: sessions whose end waits**, all in **"Video Call Demo Therapy"** (`video_call_demo_client`, counsellor
`video_call_demo_counsellor`, who asked for each end):

| Session | Seeded state | The next hourly `auto-confirm-session-ends` run |
|---|---|---|
| "Session End Demo: waiting 60 hours" | End asked for 60 hours ago (deadline in 12 hours) | Sends the client the reminder |
| "Session End Demo: past its deadline" | End asked for 76 hours ago | Confirms it automatically |
| "Session End Demo: disputed" | End asked for 30 hours ago, open review raised by the client (their words: "The call dropped after ten minutes...") | Leaves it for an administrator |
| "Session End Demo: waiting since before" | No request time, ended 10 days ago | Sends it to review (`backlog`) |

The `queue` container runs the scheduler, so these move on their own at :17 past the hour after seeding.

Running the seeder again makes a fresh copy of a demo session only once the last one by that name has moved on
(confirmed, decided or sent to review). The counsellor, the therapy and the held session are made only if missing, and
anything whose account is missing is skipped. To add it to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=AdminClientAndSessionEndDemoSeeder`.

See `documentation/features/admins-as-clients.md` and `documentation/features/session-end-confirmation.md`.

## Terms of service (SCRUM-586, `TermsOfServiceDemoSeeder`)

Every other seeded account has already agreed to the current Terms of service (`UserFactory` records it, as signing up
does), so none of them is stopped by the question. These two haven't. Password `password`; each made once.

| Username | What it is |
|---|---|
| `terms_pending_demo` | An adult who never agreed. Every page sends them to "We've published our Terms of service". |
| `terms_outdated_demo` | An adult who agreed to an earlier version (`0-demo`) 30 days ago: "We've updated our Terms of service". Once they agree, "What we hold about you" lists both versions. |

To add them to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=TermsOfServiceDemoSeeder`. See
`documentation/features/terms-of-service.md`.
