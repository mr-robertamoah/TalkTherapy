# Organisation lifecycle: create one, propose a counsellor's terms, end a membership or affiliation (SCRUM-519, UI-10)

## What was built

Three dead ends on the organisation pages are now reachable from the UI.

- **Create an organisation** -- My Organizations (`/organizations/mine/dashboard`), "Organizations I Administer",
  **Create organization**. A dialog asks for the name, an optional legal name, the registration number (with a hint
  that the team uses it to verify) and what it will do: *Work with counsellors* (provider), *Pay for members' therapy*
  (consumer), or both (at least one -- checked on the page and by the server). It posts to the existing
  `organizations.store`; the creator becomes its **Owner** and lands on the new organisation's dashboard with a
  green alert. The dashboard's "Verification pending" chip now has a one-paragraph explanation under it: the
  TalkTherapy team checks the registration; until then it isn't listed, can't invite counsellors or members and can't
  pay for anyone. (Description, email, phone and logo are added afterwards with "edit profile".)
- **Set terms** on a counsellor's row (dashboard, "Affiliated Counsellors") -- opens the terms dialog the counter-offer
  already used (`CompensationCounterOfferModal`, now able to *propose* too) and posts to
  `organization_counsellors.compensations.store`. Fixed amount, percentage (of the counsellor's rate, or of a
  negotiated rate -- the dialog now asks for that rate, which the server always required), or free; optional answer
  window. The row then says **"Terms proposed, awaiting the counsellor"**; while a negotiation waits (either way) there's
  no second "Set terms" (the server allows one at a time). When the counsellor counters, the row says to answer it
  under Requests. The first accepted terms make a pending affiliation **Active** (unchanged rule).
- **End** on a member's or a counsellor's row -- a ConfirmDialog (danger) saying what happens, with an optional reason
  (max 1000 characters). Then the row shows **Ended** and the date; its actions disappear. The member or counsellor
  gets a notification (in-app and, with a verified email, an email) including the reason. These are always sent
  (not switchable): they change who pays for someone's care.

Both tables (Counsellors, Members) became the AdminTable layout: a table from `md` up, stacked labelled cards on a
phone, so the new buttons never push the page sideways. Their invite and billing dialogs got a Cancel button.

### What ending does (and doesn't)

- **Membership**: the organisation stops paying for the person from now on -- every coverage check reads an *active*
  membership (retainer cover, the "Sponsored" badge, paying by the organisation's card). Their therapies carry on;
  paid sessions become theirs to pay. What was already charged, and sessions already on a retainer invoice, stay
  billed (the organisation used them).
- **Counsellor affiliation** (pending or active): the organisation no longer covers that counsellor's sessions for its
  members. A compensation negotiation still waiting is closed (marked inconsequential -- it could never be accepted
  any more). Earnings already made are unaffected.
- Nothing blocks ending (other than it having already ended -- "This membership has already ended." /
  "This affiliation has already ended.", 422). Proposing terms on an ended affiliation is refused (422).
- **Coming back**: an ended membership or affiliation is re-opened by a new invitation or application being accepted
  -- the same row: a member is active again (their last billing still applies); a counsellor is back to *pending*,
  so new terms must be agreed first.

## Who can do it

Only the organisation's **owners and admins** (`EnsureUserCanEndOrganizationAffiliationAction`, and the existing
`EnsureUserCanSetOrganizationCounsellorCompensationAction` for terms). A member, the counsellor themselves, another
organisation's admin or a stranger gets 403 -- and a membership/affiliation id that doesn't exist gets the same 403
(no id probing). The organisation is always read from the row, never from the request.

## Routes

| Method | Path | Name |
|---|---|---|
| POST | `/organizations` | `organizations.store` (existing; a page form now redirects to the dashboard) |
| POST | `/organization-counsellors/{id}/compensations` | `organization_counsellors.compensations.store` (existing) |
| POST | `/organization-members/{id}/end` | `organization_members.end` (new, `reason` optional) |
| POST | `/organization-counsellors/{id}/end` | `organization_counsellors.end` (new, `reason` optional) |

Migration `2026_12_13_100000_add_ending_to_organization_affiliations`: `ended_at`, `ended_by_id` (indexed, no foreign
key) and `end_reason` on `organization_members` and `organization_counsellors`, all nullable.

## How to try it

Run `docker compose up -d`, migrate, and seed (or run `OrganizationLifecycleDemoSeeder` alone -- see Test data).
Open http://localhost:8000. Check each at 390px and 1280px wide.

1. **Create** -- log in as `org_lifecycle_outsider`. Avatar menu, My Organizations. In "Organizations I Administer"
   press **Create organization**. Submit with nothing ticked under "What will it do?": "Choose at least one of the
   two." Fill name "QA Clinic", registration "REG-QA-1", tick both, **create organization**. Expected: the QA Clinic
   dashboard, a green alert, the amber "Verification pending" chip and the explanation paragraph; back on My
   Organizations it is listed with **Owner**. Re-using "REG-QA-1" shows "The registration number has already been
   taken."
2. **Set terms** -- log in as `org_lifecycle_owner` (or `org_lifecycle_admin`), open "Lifecycle Demo Collective"'s
   dashboard (My Organizations, open dashboard). Dr. Lifecycle TermsCounsellor reads "Affiliated -- awaiting
   compensation agreement". **set terms**: a dialog titled "Set terms for Dr. Lifecycle TermsCounsellor"; choose
   Percentage, "A negotiated rate" (a rate field appears), fill it, **send terms**. Expected: the row reads "Terms
   proposed, awaiting the counsellor" and its "set terms" button is gone. Log in as `org_lifecycle_terms_counsellor`:
   the proposal is on their My Organizations dashboard to accept -- accepting makes the row **Active** for the owner.
3. **End a membership** -- as `org_lifecycle_owner`, Members: `org_lifecycle_member`'s **end**. The dialog names
   them, says what ending does, offers "Reason (optional)". Type a reason, **end membership**. Expected: the row reads
   "Ended" with today's date; no buttons. `org_lifecycle_former_member`'s row is already Ended. Log in as
   `org_lifecycle_member`: the bell has "Your organization membership ended" with the reason; My Memberships shows
   Ended; Mailpit (http://localhost:8027) has the email.
4. **End an affiliation** -- same for Dr. Lifecycle ActiveCounsellor (**end affiliation**). Log in as
   `org_lifecycle_active_counsellor`: the bell has "Your organization affiliation ended".
5. **Refusals** -- these are API-level (no button is shown to them), covered by Pest: a member, the counsellor, another
   organisation's admin and a stranger all get 403 posting to the end/terms routes.

## Test data

Seeded by `OrganizationLifecycleDemoSeeder` (password `password`): `org_lifecycle_owner`, `org_lifecycle_admin`,
`org_lifecycle_terms_counsellor`, `org_lifecycle_active_counsellor`, `org_lifecycle_member`,
`org_lifecycle_former_member`, `org_lifecycle_outsider` -- see "Organisation lifecycle" in
`documentation/seeded-data.md`. After ending things, the seeder doesn't re-open them; re-invite from the dashboard.

## Tests

`tests/Feature/OrganizationLifecycleTest.php` (creation, terms, ending, forbidden cases, re-joining, the seeder),
`tests/js/organizationStatus.test.mjs` (row states and the terms payload), plus the two notifications in
`NotificationCenterTest` / `NotificationChoicesTest`.
