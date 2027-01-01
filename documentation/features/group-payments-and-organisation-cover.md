# Group payments and organisation cover (SCRUM-594, SCRUM-595)

## What was built

### Every group payment goes to the counsellors (SCRUM-594)

- A member's payment for a group (its place, or a place in one of its sessions) goes **wholly to the group's
  counsellors**, less the usual platform fee. It is split equally among the counsellors active when it is paid (any
  minor-unit remainder on the first), and each counsellor's part pays the fee (a fee-free period applies as usual). A
  provider organisation's revenue share, where a counsellor has one, comes out of that counsellor's part as before.
- The "percentage for the counsellors" setting and a client creator's "share" are gone from the create/edit group form,
  its validation and the group's payment details. Old groups keep the keys in `payment_data`; nothing reads them.
- A payment is never divided again: a counsellor who joins later shares only in payments made after they join.
- The one calculation is `App\Actions\GroupTherapy\SplitGroupPlaceAmongCounsellorsAction`. A member's own payment
  (`GenerateCounsellorEarningsAction`), an organisation's card charge for a place (`ChargeOrganizationForModelAction`)
  and a retainer's invoice lines for a place (`RecordOrganizationInvoiceLineForSessionAction`) all use it.
- `php artisan group-payments:report-unallocated` is a one-off, read-only report of successful group payments whose
  amount was not all recorded as counsellor earnings (the old percentage, or an old label-only "organisation pays").

### Organisations paying for group places (SCRUM-595; only while `ORGANIZATIONS_ENABLED` is on)

- **The creator's one-off choice.** Creating a paid group asks "Accept members whose organisation pays for them?"
  (required). It is stored on the group (`accepts_sponsored_members`, `sponsored_members_decided_at`) and can never be
  changed: the edit form doesn't offer it and the update ignores it. A group made before this (or while organisations
  were off) counts as **not accepting** until its creator chooses once, in the group page's Payment section ("Accept
  them" / "Don't accept them", confirmed first; `PATCH /group-therapies/{id}/organization-sponsorship`, 409 once
  chosen, 404 while organisations are off). Only for a paid group that hasn't ended. The creator makes it; if the
  creator's account is gone, a platform administrator overseeing the group may, and that is recorded in the admin audit.
- **Everyone sees the setting** in a paid group's Payment section ("Organisation-sponsored members: Accepted / Not
  accepted / Not chosen yet"). Counsellors are told that joining accepts it -- on the group page, on a counsellor
  invitation link's page, and on a pending group invitation or offer in Requests.
- **Who is covered** (one rule, `App\Support\GroupPlaceCover`). A member is covered iff their organisation covers
  them (a retainer that includes group therapy, or pay-per-use when they choose it) **and**:
  - the group accepts organisation-sponsored members;
  - the member didn't create the group themselves: an organisation never pays for a group its own member made;
  - the organisation has set a **group place cap** for them (Members -> billing -> "Most paid for a group place"),
    and the place's price is at or below it, in the same currency. No cap, no group cover. A price rise above the cap
    stops cover from the next charge or invoice line.

  When one of the last two stops cover that would otherwise apply, the Payment section says why. No counsellor's terms
  with the organisation come into it, so a counsellor who joins later is covered automatically. One-to-one therapy is
  unchanged (its counsellor's terms).
- **No counsellor, no payment.** A group place can't be paid for -- by the member or an organisation -- while no
  counsellor would share the payment. The page says "Payment opens once a counsellor has joined this group".
- **Who shares a place:** the group's active counsellors, less anyone who joined after the session paid for ended
  (`GroupTherapy::payableCounsellorsFor`) -- the same for the member's payment, the card charge and the retainer.
- **Provider revenue share:** a counsellor's provider organisation takes its share of their part of a group place
  whoever pays -- the member or the member's organisation (card or retainer).
- **Never paid twice:** an organisation charge waits while the member's own checkout holds the price (up to an hour).
  A second successful payment for the same member's place is not accepted: it is recorded "Already paid: refunded",
  refunded in full automatically, and the payer is told.
- **What an organisation pays:** the group's listed price for the member's place -- exactly what the member would pay
  -- split among the counsellors like the member's own payment. The retainer's invoice lines and the pay-per-use card
  charge use the same calculation. The price snapshot and hold (SCRUM-605/612) apply to the card charge as before.
- **Pay-per-use from the group page.** A member whose organisation would pay per use sees "Who pays for your place?"
  with "Paid by <organisation>" and "I pay myself", then Continue -- in the Payment section for a per-therapy group,
  and in a session's actions for a per-session group. Choosing the organisation charges its card on file at once (no
  checkout page) and the page says whether it was paid, is being confirmed, or failed. A retainer-covered member sees
  "covered under <organisation>'s plan" instead, with no pay button.

## How to try it

Local stack, `ORGANIZATIONS_ENABLED=true` in `.env.docker`, seeded data (see Test data).

1. **Organisation pays per use.** Sign in as `org_demo_payperuse_member` and open "Org Sponsored Demo Group"
   (`/group-therapies/{id}`; it is on their therapies list). In Payment: "Organisation-sponsored members: Accepted ...",
   and "Who pays for your place?" with "Paid by Org Demo Wellness Collective" selected. Press Continue. Success: "Your
   organisation has paid for your place.", the section shows Paid, and the group card shows "Paid by Org Demo Wellness
   Collective". As `org_demo_admin`, `/organizations/1/reconciliation` lists a new group row of USD 40.00 split between
   the two counsellors (USD 20.00 each, less the fee) -- `org_demo_applicant` has no terms with the organisation and is
   paid anyway.
2. **The one-off choice for an existing group.** Sign in as `org_demo_member`, open "Sponsorship Choice Demo Group".
   Payment shows "Not chosen yet, so not accepted" and the choice. Press "Accept them", confirm. Success: "Saved. This
   choice can't be changed." and the line now reads "Accepted ...". The choice is gone; trying again through the API
   answers 409.
3. **Creating a group.** As any verified user, Create group therapy, choose Paid: the form asks "Accept members whose
   organisation pays for them?" and says each member's payment goes to the counsellors after the platform fee. Leaving
   the choice empty is refused with "Choose whether this group accepts members whose organisation pays for them."
4. **A counsellor's view.** As `org_demo_counsellor`, open "Org Sponsored Demo Group": the setting is shown with "Counsellors
   who join accept this setting...". No payment choice.
5. **The report.** `docker compose exec php php artisan group-payments:report-unallocated` -- on a local seed it lists
   any seeded group payments made the old way; it changes nothing.
6. **Organisations off.** Set `ORGANIZATIONS_ENABLED=false` and recreate the php container: no setting, no choice, no
   "Paid by" option anywhere; the create form doesn't ask.

7. **The group place cap.** As `org_demo_admin`, open the organisation's Members, choose billing for
   `org_demo_payperuse_member`: "Most paid for a group place" shows USD 100. Set it to 30 and save; as
   `org_demo_payperuse_member`, "Org Sponsored Demo Group" (USD 40) now says "This group's price is above what your
   organisation pays for a group place..." and offers no "Paid by". Clearing the cap says it hasn't set one yet.

## Test data

- `org_demo_payperuse_member` / `password` -- unpaid member of "Org Sponsored Demo Group" (accepts; USD 40 per
  therapy; payments simulated, so nothing is sent to a provider; run by `org_demo_counsellor` and
  `org_demo_applicant`). Pay-per-use member of "Org Demo Wellness Collective", which has a card on file.
- `org_demo_member` / `password` -- creator of "Sponsorship Choice Demo Group" (not chosen yet). Also the retainer
  member of "Org Retainer Demo Group" (accepts), billed at its listed price on the open invoice.
- `org_demo_counsellor` / `password` -- a counsellor of both groups above.
- `org_demo_admin` / `password` -- the organisation's reconciliation page, `/organizations/1/reconciliation`, and
  Members -> billing (group place cap: USD 100 for both demo members).

All are seeded by `DatabaseSeeder` (local only); see `documentation/seeded-data.md`.

## Tests

`tests/Feature/GroupPaymentsAndOrganisationCoverTest.php` (the rules end to end),
`tests/Feature/GroupPlaceCoverRulesTest.php` (own group, the cap, no counsellor, creator gone, one resolver, one price,
never paid twice, the report), `tests/js/organisationPays.test.mjs`,
and the updated `ChargeOrganizationForGroupTest`, `RecordOrganizationInvoiceLineForGroupSessionTest`,
`GetRetainerCoveringOrganizationActionTest`, `EnsureOrganizationCanPayForModelActionTest`,
`GenerateCounsellorEarningsActionTest`.
