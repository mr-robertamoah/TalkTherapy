# Revenue-share terms in the compensation negotiation (SCRUM-541, P8-1)

## What was built

A verified provider organisation can now agree, with a counsellor, a **share of the counsellor's personal earnings**
(what clients pay the counsellor directly -- not sessions the organisation pays for). It is part of the existing
compensation negotiation: the organisation proposes it with the terms, the counsellor accepts, rejects or counters it,
and the organisation can counter back. Design: `documentation/provider-organisation-payouts-proposal.md`, section 4.1.

This ticket is **only the terms**. Nothing splits an earning or pays an organisation yet (later P8 tickets); the agreed
share is stored and shown.

- **Stored** in the new nullable `organization_counsellor_compensations.revenue_share_bps` (unsigned smallint, basis
  points: 1500 = 15%). Migration `2026_12_28_000000_add_revenue_share_bps_to_organization_counsellor_compensations_table`
  (reversible). Null = no share. A share of 0% is stored as null.
- **Proposed / countered** with an optional `revenueShareBps` (integer 0..10000) on the existing endpoints. It travels in
  the negotiation request's `data`, and the accepted round's value is copied into the new compensation row.
- **Who may take a share**: only an organisation that is verified, a provider and not deleted
  (`Organization::canTakeRevenueShare()`). Checked when proposing, countering (either side) and accepting.
- **One at a time**: a counsellor shares with at most one organisation. A share is refused (422, one generic message)
  when another organisation's ACTIVE affiliation has a share in its latest agreed terms, or another organisation's
  negotiation still pending carries one. Renegotiating with the same organisation is fine. The check runs under a lock
  on the counsellor row -- the first statement of the transaction that writes -- and again at accept time.
- **Accepting a share is confirmed**: wherever a counsellor (or organisation) can accept the terms -- My Organizations,
  the dashboard's "needs action" and the Requests dialog (`RequestBadge.vue`) -- the terms and the share are shown
  (`CompensationTermsSummary.vue`), and accepting terms with a share asks first, stating the %.
- **Emails**: the "new terms proposed" and "terms accepted" emails add a line with the share when there is one.

### On screen

- **Organisation dashboard** (`/organizations/{id}/dashboard`, `Organization/Show.vue`), "Affiliated Counsellors"
  (`CounsellorsSection.vue`): **set terms** opens the terms dialog (`CompensationCounterOfferModal.vue`), which now has
  *"Organization's share of the counsellor's personal earnings (%, optional)"* -- a percentage with up to two decimals,
  sent as basis points. Only shown when the organisation is a verified provider. The Compensation column shows
  "Organization's share: 15%" under the terms when the agreed terms carry one.
- The organisation's **Pending Applications & Invites** (`RequestQueueSection.vue`) shows the share of a counter-offer
  waiting on it; **counter-offer** opens the same dialog, its share field pre-filled with the share on the table.
- **My Organizations** (`/organizations/mine/dashboard`, `Organization/MyOrganizations.vue`):
  - "Organizations I Counsel With" (`MyAffiliationsSection.vue`) shows the agreed share from the latest accepted
    terms, e.g. "Organization's share: 15%".
  - The counsellor's request queue (`MyOrganizationRequestQueueSection.vue`) shows a proposal's share; their
    counter-offer dialog shows the share field (pre-filled) when the organisation can take one.

## Routes (all existing)

| Method | Path | Name | New |
|---|---|---|---|
| POST | `/organization-counsellors/{id}/compensations` | `organization_counsellors.compensations.store` | optional `revenueShareBps` |
| POST | `/requests/{requestId}/compensation-counter-offer` | `requests.compensation_counter_offer` | optional `revenueShareBps` |
| POST | `/api/requests/{requestId}` | `requests.respond` | accept re-checks the share rules |
| GET | `/organization-counsellors/{id}/compensations` | `organization_counsellors.compensations.index` | rows carry `revenueShareBps` |
| GET | `/organization-counsellors/{id}/compensations/negotiation-state` | `organization_counsellors.compensations.negotiation_state` | `proposedTerms.revenueShareBps` |
| GET | `/organizations/mine/counsellor-affiliations` | `organizations.mine.counsellor_affiliations` | `compensation.revenueShareBps` |
| GET | `/organizations/mine/requests`, `/organizations/{id}/requests` | `organizations.mine.requests`, `organizations.requests.index` | `proposedTerms.revenueShareBps`, `revenueShareAllowed` |

Refusals (422, JSON `message`, or `error` from `requests.respond`) are worded in `lang/en/organizations.php`,
`revenue_share.errors.*`: out of range, not a whole number (incl. `true`/`false`), not a verified provider, and one
generic `unavailable` for both "already sharing with another organisation" and "another organisation's share proposal
pending".

## How to try it

Run `migrate`, then seed (`DatabaseSeeder` includes it, or
`docker compose exec -u www-data php php artisan db:seed --class=RevenueShareTermsDemoSeeder`). Sign in at
http://localhost:8000/login; every password is `password`.

1. **See an agreed share.** Sign in as `revshare_demo_agreed_counsellor`, open My Organizations
   (`/organizations/mine/dashboard`). Under "Organizations I Counsel With", *Revenue Share Demo Clinic* shows
   "Free" and **"Organization's share: 15%"**; *Revenue Share Demo Second Clinic* shows "Free" with no share line.
2. **Answer a proposal with a share.** Sign in as `revshare_demo_pending_counsellor`, My Organizations. The pending
   compensation negotiation shows "Proposed: GHS 5000" and **"Organization's share: 12.5%"**.
   - **accept**: a dialog asks "Accept these terms?" stating the 12.5%; confirm, and the affiliation becomes Active and "Organizations I Counsel With" shows "Organization's share: 12.5%".
   - or **counter-offer**: the dialog's share field is pre-filled with 12.5; change it (e.g. 10) and send. Then sign in
     as `revshare_demo_owner`, open the clinic's dashboard: under Pending Applications & Invites the counter shows
     "Organization's share: 10%"; accept it, and the counsellor's row shows "Organization's share: 10%".
3. **Propose a share.** As `revshare_demo_owner`, on the clinic's dashboard, **set terms** for Dr. RevShare New: pick
   Free, type 20 in the share field, send. The row says the terms await the counsellor; signing in as
   `revshare_demo_new_counsellor` shows the proposal with "Organization's share: 20%".
   - Typing 150, -5 or 12.345 shows "Enter a percentage from 0 to 100, with at most two decimals." and sends nothing.
4. **One organisation at a time.** As `revshare_demo_other_owner`, open *Revenue Share Demo Second Clinic*'s
   dashboard, **set terms** for Dr. RevShare Agreed with a share of 10: refused with "A revenue share can't be agreed
   for this counsellor right now." (the same message whatever the reason, so no organisation learns about another's
   deal). Sending the same terms with the share field empty works.
5. **Not a verified provider.** As `revshare_demo_unverified_owner`, the *Revenue Share Demo Unverified Clinic*
   dashboard has no counsellors, so there are no terms to set at all: an unverified organisation can't take any on.
   The dialog's share field only appears for a verified provider (`canTakeRevenueShare`), and a direct POST with
   `revenueShareBps` from an organisation that can't take a share gets 422 "Only a verified organization that works
   with counsellors can agree a share ..." (covered by `tests/Feature/RevenueShareTermsTest.php`).

## Test data

| Account (password `password`) | Use it for |
|---|---|
| `revshare_demo_agreed_counsellor` | Seeing an agreed 15% share on My Organizations; the target of the refused second share. |
| `revshare_demo_pending_counsellor` | Accepting or countering a pending proposal with a 12.5% share. |
| `revshare_demo_new_counsellor` | Receiving a fresh proposal with a share. |
| `revshare_demo_owner` | Proposing a share (Revenue Share Demo Clinic); answering the counsellor's counter. |
| `revshare_demo_other_owner` | Being refused a share for a counsellor who already shares (Revenue Share Demo Second Clinic). |
| `revshare_demo_unverified_owner` | An organisation that can't take a share (no field; refused by the server). |

Full roster: `documentation/seeded-data.md`, "Revenue-share terms".

## Tests

`tests/Feature/RevenueShareTermsTest.php` (propose, accept, counter both ways, 0 normalised, range, verified provider,
one-share rule at propose/counter/accept, pending proposals, renegotiation, ended/dropped/deleted affiliations not
counting, regression without a share, who sees it, the seeder); `tests/js/organizationStatus.test.mjs`
(`revenueShareBps`, `revenueSharePercent`, `compensationPayload`).
