# Group payments and organisation cover (SCRUM-594, SCRUM-595, SCRUM-616)

> **SCRUM-616 (2027-01-01) changed who covers a group place:** an organisation's **retainer covers one-to-one therapy
> only**. Group places are paid **per use only** ("Paid by <organisation>", at the listed price, within the cap), and for
> a group paid per session that offer is worked out **per session**. A retainer-covered client can also choose "I'll pay
> for this therapy myself" on a one-to-one therapy. See "SCRUM-616" below; the SCRUM-595 text is updated to match.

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
  (`GenerateCounsellorEarningsAction`) and an organisation's card charge for a place (`ChargeOrganizationForModelAction`)
  use it (a retainer's invoice lines did too until SCRUM-616; a retainer bills no group place now).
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
- **Who is covered** (one rule, `App\Support\GroupPlaceCover`). A member is covered iff their organisation pays for them
  **per use** and they choose it (SCRUM-616: on pay-per-use or retainer billing alike, but never automatically by the
  retainer) **and**:
  - the group accepts organisation-sponsored members;
  - the member didn't create the group themselves: an organisation never pays for a group its own member made;
  - the organisation has set a **group place cap** for them (Members -> billing -> "Most paid for a group place"),
    and the place's price is at or below it, in the same currency. No cap, no group cover. A price rise above the cap
    stops cover from the next charge. For a group paid per session the price is each session's (SCRUM-616).

  When one of the last two stops cover that would otherwise apply, the Payment section says why. No counsellor's terms
  with the organisation come into it, so a counsellor who joins later is covered automatically. One-to-one therapy is
  unchanged (its counsellor's terms).
- **No counsellor, no payment.** A group place can't be paid for -- by the member or an organisation -- while no
  counsellor would share the payment. The page says "Payment opens once a counsellor has joined this group".
- **Who shares a place:** the group's active counsellors, less anyone who joined after the session paid for ended
  (`GroupTherapy::payableCounsellorsFor`) -- the same for the member's payment and the card charge.
- **Provider revenue share:** a counsellor's provider organisation takes its share of their part of a group place
  whoever pays -- the member or the member's organisation's card.
- **Never paid twice:** an organisation charge waits while the member's own checkout holds the price (up to an hour).
  A second successful payment for the same member's place is not accepted: it is recorded "Already paid: refunded",
  refunded in full automatically, and the payer is told.
- **What an organisation pays:** the group's listed price for the member's place -- exactly what the member would pay
  -- split among the counsellors like the member's own payment. The price snapshot and hold (SCRUM-605/612) apply to the
  card charge as before.
- **Pay-per-use from the group page.** A member whose organisation would pay per use sees "Who pays for your place?"
  with "Paid by <organisation>" and "I pay myself", then Continue -- in the Payment section for a per-therapy group,
  and in a session's actions for a per-session group. Choosing the organisation charges its card on file at once (no
  checkout page) and the page says whether it was paid, is being confirmed, or failed. (SCRUM-616: a member on a
  retainer sees the same -- the retainer itself covers no group place, but the organisation may pay per use.)

### SCRUM-616: retainer for one-to-one therapy only; group places per use, offered per session

- **The retainer covers one-to-one therapy only** -- with a counsellor the organisation has terms with, as before. It
  never covers a group place: `GetRetainerCoveringOrganizationAction` answers "not covered" for any group, so the
  payment gate, the invoice lines (`RecordOrganizationInvoiceLineForSessionAction` writes none for a group session), the
  per-session roster, the "Paid by" badge and the group page (no `orgRetainerCoverage`) all follow. A retainer member in
  a paid group pays for their place themselves, or chooses "Paid by <organisation>" per use.
- **Retainer members and group places, per use (the product owner's decision A).** On a retainer too, "Include group
  therapies" and "Most paid for a group place" mean the member may choose "Paid by <organisation>" for a group place at
  each payment, at its listed price within the cap, charged to the organisation's card on file (no card, no offer).
  Edit billing says so for a retainer: "Your retainer covers one-to-one therapy with your counsellors automatically.
  Group places aren't covered by the retainer; if you include group therapies, your member can choose to have you pay
  for a group place each time...".
- **"I'll pay for this therapy myself"** (one-to-one only). A client whose retainer covers a therapy sees, in its Payment
  section, "Your organisation's cover" with the button. It is confirmed first ("Sessions that have already started stay
  covered by your organisation; from the next session, you pay yourself... This can't be changed later."). Sessions that
  had started before the choice -- held, or running at that moment -- stay the organisation's: billed when held, readable,
  shown as covered, never charged to the client. From the next session the client pays as anyone paying for themselves
  does, and no invoice line is written. It is one choice per therapy and can't be undone. The organisation
  isn't told -- it only stops being billed; only the client is sent the choice (`orgCoverOptOut`), never its counsellor.
  Refused (with a reason): a therapy that has ended, one no retainer covers, and one paid once for the whole therapy
  once a session of it has started or been billed (the client would pay the whole price on top).
  `POST /therapies/{id}/organization-cover/decline`, 404 while organisations are off.
- **The per-session offer.** For a group paid per session, whether "Paid by <organisation>" is offered is worked out for
  each session at its own price (an in-person session may cost more than the cap while an online one doesn't). The page
  gets the answer for each session type (`sessionOrganizationCover`); a session's pay controls show the offer only
  within the cap, and otherwise say why ("This session's price is above what your organisation pays for a group place,
  so you pay for it yourself."). The charge itself already checked the session's price.
- **Existing retainer lines for group sessions.** `organizations:report-group-overbilling` now also lists every retainer
  line for a group session left after SCRUM-596's reasons, as `retainer_covers_no_groups`. `--fix` removes simulated ones
  on unsettled invoices; a real one only with `--include-old-rule` (otherwise "real: ask the product owner", exit 1); a
  settled one is "settled under the earlier rule -- nothing to do". A session with such a line counts as paid for the
  member (the strict gate opens it, and it can't be charged again). See the production checklist.

## How to try it

SCRUM-616 first (steps 8-11), then the SCRUM-595 steps -- updated where the retainer used to cover a group.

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

8. **The retainer doesn't cover a group; the organisation may pay per use.** Sign in as `org_demo_member` (retainer) and
   open "Org Retainer Demo Group": no "covered" line, no "Paid by" badge. Its session now -> session details: "Who pays
   for your place?" with "Paid by Org Demo Wellness Collective" (their retainer includes group therapy, USD 100 cap) and
   "I pay myself"; choosing the organisation and Continue pays it (simulated). Yesterday's held session is on the open
   invoice from before SCRUM-616, so it counts as paid for them.
9. **"I'll pay for this therapy myself".** As `org_demo_member`, open "Org Retainer Demo Therapy (Per Session)". Payment
   shows "Your organisation's cover" -- "This therapy is covered under Org Demo Wellness Collective's plan..." and "I'll
   pay for this therapy myself". Press it, read the dialog, confirm. Success: "Done. You pay for this therapy yourself
   from the next session.", the box now reads "You chose to pay for this therapy yourself. Sessions that had already
   started stay covered...", and the session running now still shows "covered" (it started before the choice); the
   next session will offer a Pay button. "Org Retainer Demo Therapy (Paying Myself)"
   shows the chosen state from the start. As `org_demo_counsellor`, the same therapy shows no such box.
10. **The per-session offer.** As `org_demo_payperuse_member`, open "Org Per-Session Demo Group" (USD 40 online, USD 150
    in person; cap USD 100). Its session now is in person: open the session's details -- "This session's price is above
    what your organisation pays for a group place, so you pay for it yourself." and only the plain Continue (payments
    are simulated). An online session of the same group would offer "Paid by Org Demo Wellness Collective".
11. **Billing settings.** As `org_demo_admin`, Members -> edit billing for `org_demo_member`: "How the organisation pays"
    = Retainer, the text saying the retainer covers one-to-one therapy and group places are paid per use when the member
    chooses, then "Include group therapies" and the USD 100 cap.

7. **The group place cap.** As `org_demo_admin`, open the organisation's Members, choose billing for
   `org_demo_payperuse_member`: "Most paid for a group place" shows USD 100. Set it to 30 and save; as
   `org_demo_payperuse_member`, "Org Sponsored Demo Group" (USD 40) now says "This group's price is above what your
   organisation pays for a group place..." and offers no "Paid by". Clearing the cap says it hasn't set one yet.

## Test data

- `org_demo_payperuse_member` / `password` -- unpaid member of "Org Sponsored Demo Group" (accepts; USD 40 per
  therapy; payments simulated, so nothing is sent to a provider; run by `org_demo_counsellor` and
  `org_demo_applicant`). Pay-per-use member of "Org Demo Wellness Collective", which has a card on file.
- `org_demo_member` / `password` -- creator of "Sponsorship Choice Demo Group" (not chosen yet). Retainer member (group
  therapy included, USD 100 cap -- per use only, SCRUM-616) of "Org Retainer Demo Group" (accepts; payments simulated; a
  session active now): its held session bills nothing now; a hand-seeded line as the code before SCRUM-616 wrote it is
  on the open invoice, for the report (`retainer_covers_no_groups`). Client of "Org Retainer Demo Therapy (Per Therapy)" and "(Per
  Session)" (covered; the opt-out is offered) and "(Paying Myself)" (already opted out).
- `org_demo_payperuse_member` / `password` -- also the unpaid member of "Org Per-Session Demo Group" (USD 40 online,
  USD 150 in person, an in-person session active now; payments simulated).
- `org_demo_counsellor` / `password` -- a counsellor of both groups above.
- `org_demo_admin` / `password` -- the organisation's reconciliation page, `/organizations/1/reconciliation`, and
  Members -> billing (group place cap: USD 100 for both demo members).

All are seeded by `DatabaseSeeder` (local only); see `documentation/seeded-data.md`.

## Tests

`tests/Feature/RetainerOneToOneOnlyTest.php` and `tests/js/retainerOneToOne.test.mjs` (SCRUM-616),
`tests/Feature/GroupPaymentsAndOrganisationCoverTest.php` (the rules end to end),
`tests/Feature/GroupPlaceCoverRulesTest.php` (own group, the cap, no counsellor, creator gone, one resolver, one price,
never paid twice, the report), `tests/js/organisationPays.test.mjs`,
`tests/Feature/RetainerGroupBillingTest.php` (the report; a retainer bills no group session),
and the updated `ChargeOrganizationForGroupTest`, `RecordOrganizationInvoiceLineForGroupSessionTest`,
`GetRetainerCoveringOrganizationActionTest`, `EnsureOrganizationCanPayForModelActionTest`,
`GenerateCounsellorEarningsActionTest`.
