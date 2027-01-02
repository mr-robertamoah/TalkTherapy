# Organisation pages on phones, a way out of billing suspension, readable statuses (SCRUM-520, UI-11)

## What was built

- **Phone layout.** The organisation pages keep a 16px side gutter below 640px (`px-4`; Show, My Organizations,
  Reconciliation and Payment Method already had it after SCRUM-511 -- checked, kept). The dashboard's "edit profile"
  button sits in the header row beside the name (SCRUM-511 had already moved it out of absolute positioning; checked,
  kept). The dashboard's Counsellors and Members tables, and both Reconciliation tables, use the admin area's
  AdminTable layout: a real table from `md` (768px) up, and below it each row as a stacked card with a label above every
  value -- nothing scrolls sideways at 390px.
- **Billing suspension has a way out.** The red "Billing suspended" box on Billing Reconciliation now says what it
  means (members on a retainer can't start sessions the organisation pays for), since when, and **how to restore
  billing**: 1) a link to **Update the payment method**, 2) the TalkTherapy team then retries the failed invoice and
  lifts the suspension once it's paid, with a pointer to Contact Us. There is **no "Retry now"** for organisations:
  the only retry (`admin.organization_invoices.retry_settlement`) and the lift are platform-admin actions (SCRUM-245,
  SCRUM-513), deliberately not exposed to organisations.
- **Statuses as words**, each with one line saying what it means, instead of lower-cased enum names:
  - charges: Processing / Paid / Failed / Not completed;
  - the counsellor's payout: Not paid out yet / Payout starting / Payout in progress / Paid out / Payout failed /
    Partly paid out (the server's `MIXED`);
  - retainer invoices: Open / Charging / Paid / Payment failed;
  - a member's billing (Members list and the billing dialog): Retainer, Pay per use (per therapy / per session), or
    "No billing set", each explained (e.g. SCRUM-616: "One-to-one sessions with your counsellors are added to one
    invoice per period, charged to your card when the period ends. Group places aren't covered."). The dialog's
    explanation follows the chosen mode. SCRUM-616: for a retainer the dialog also says the retainer covers one-to-one
    therapy automatically and that, with "Include group therapies", the member can choose to have the organisation pay
    for a group place each time (listed price, up to the cap, charged to its card); the dialog reads "How the
    organisation pays".
  An unexpected value shows "Unknown", never a raw enum. The mapping is `Support/organizationStatus.js`.
- **Invoice sessions open from a real button**: each invoice row has "show sessions (N)" / "hide sessions", a
  `<button>` with `aria-expanded` and `aria-controls` pointing at the sessions it reveals (was a clickable `<tr>`).
- **Dialogs are named and have Cancel**: Edit Organization Profile, Add an Admin, Invite a Counsellor / Member,
  Billing, the terms dialog and Create organization -- each a titled Modal with Cancel (secondary) beside the action
  in a footer that stays in view; none closes while it's saving.
- **My Organizations**: the page heading is the one `h1`; the counsellor section that repeated "My Organizations" is
  now "Organizations I Counsel With"; the two "Browse Organizations" lists are now "Find an Organization to Counsel
  With" (counsellors only) and "Find an Organization to Join as a Member" -- one component (`BrowseOrganizationsSection`,
  replacing two near-copies). Each has a **search by name**: the lists are paginated, so it's a `?search=` on the
  existing `organizations.index` (name contains the text, wildcards matched literally, at most 100 characters), typed
  with a short delay; only the latest answer is shown, and an empty result names the search.

## How to try it

Run `docker compose up -d` and seed. Use a 390px-wide window and a 1280px one for each step.

1. **Suspension** -- log in as `suspended_demo_admin`, My Organizations, "Suspended Demo Collective", open dashboard,
   "billing reconciliation". Expected: the red box with "To restore billing:" and two steps; "Update the payment
   method" opens the Payment Method page. The failed invoice reads "Payment failed" with its explanation. At 390px the
   invoice is a card (Period, Amount, Status) and nothing scrolls sideways.
2. **Statuses and the invoice button** -- log in as `org_demo_admin`, open "Org Demo Wellness Collective"'s
   dashboard, "billing reconciliation" (`/organizations/1/reconciliation`). Financed sessions show e.g. "Paid --
   Charged to your card." and a payout status in words. Retainer invoices: Tab to "show sessions (1)" and press
   Enter -- the sessions appear under it and a screen reader hears "expanded"; press again to hide.
3. **Members billing** -- same account, dashboard, Members: each row's billing is a word plus a line ("Retainer --
   One-to-one sessions with your counsellors are added to one invoice per period..."). "edit billing": the dialog is
   titled "Billing for <name>", the explanation under "How the organisation pays" changes with the choice, a retainer
   explains group places paid per use (SCRUM-616), and **cancel** closes it.
4. **Dialogs** -- "edit profile", "add admin" (as the owner), "invite counsellor", "invite member": each has a title
   and a cancel button.
5. **My Organizations search** -- log in as `org_demo_counsellor` (a counsellor and a member, so both lists show).
   One "My Organizations" heading; "Organizations I Counsel With"; under "Find an Organization to Counsel With" type
   "Wellness" -- the list narrows to "Org Demo Wellness Collective"; type "zzz" -- "No organizations match "zzz"."
   Clear it -- the full list returns. Same under "Find an Organization to Join as a Member" (only organisations open
   to self-applications are listed there).

## Test data

- `suspended_demo_admin` -- owns "Suspended Demo Collective", billing-suspended with a failed retainer invoice.
- `org_demo_admin` -- owns "Org Demo Wellness Collective" (id 1 in a fresh seed): financed sessions, a settled and an
  open retainer invoice, members on retainer and pay per use.
- `org_demo_counsellor` -- a verified counsellor, for both browse lists.
- The SCRUM-519 "Lifecycle Demo Collective" accounts (`org_lifecycle_*`) work for the dashboard lists too.
See `documentation/seeded-data.md`.

## Tests

`tests/Feature/OrganizationDirectoryControllerTest.php` (search: by name, literal wildcards, with the role filter, the
100-character cap), `tests/js/organizationStatus.test.mjs` (every status mapping, billing modes).
