# A guardian pays for their minor ward's place (SCRUM-593, M1-M6)

Minors often have no card of their own. A guardian can now pay for their minor ward's 1:1 therapy, group place or
session from the Guardian Hub (`/guardian/wards`). The payment counts exactly as if the ward had paid: the ward gets
access, and counsellors and organisations earn the same way.

Milestones: M1 SCRUM-619 (who paid is recorded), M2 SCRUM-620 (the guardian may pay, backend), M3 SCRUM-621 (refunds,
notices, who-paid wording), M4 SCRUM-622 (the hub's pay cards), M5 SCRUM-623 (seed data, this doc, the group name on
the cards and the guardian's refund button), M6 SCRUM-624 ("Ask a guardian to pay"). Decisions are in `documentation/decision-log.md` under each ticket.

## What was built

### Who can pay

- Any guardian "that counts" (an active guardianship, guardian an adult, ward a minor) can pay for their ward's place.
  Anyone else -- a stranger, an ended guardianship, a guardian of an adult ward -- gets the same generic 403, so the
  app never says whether a guardianship exists.
- The ward can still pay for themselves. Whoever pays first covers the place.
- The guardian can't pay through an organisation (422). The organisation paths also refuse to pay for anyone other than
  the person asking.
- A 1:1 therapy the ward's organisation covers on a retainer can't be paid by the guardian (422 "Your ward's
  organisation covers this therapy, so there is nothing for you to pay."), unless the ward has turned the cover down.
- A payment that started while the rules held still counts if the guardianship ends or the ward turns 18 before it
  finishes.

### One payment per place

- A place (a 1:1 therapy, a session, or one member's group place) is paid once. A second successful payment is
  recorded as `ALREADY_PAID` and refunded automatically; the place stays paid.
- While someone else's checkout for the same place is open, a new one is refused with 409: "Someone else has already
  started paying for this. Their checkout holds the price for up to an hour...".
- Data: `transactions.user_id` is whose place it is (the ward); `transactions.payer_id` is who paid (the guardian).
  They are the same person when someone pays for themselves.

### The Guardian Hub pay cards

- `/guardian/wards` has a "Pay for <first name>" section for each minor ward. It lists the ward's unpaid 1:1 therapies
  and group places paid per therapy, and the next sessions of those paid per session. The list comes from
  `GET /guardian/wards/{ward}/payables`, which runs the payment's own checks, so it never offers what the payment
  would refuse. With nothing to pay it says "Nothing to pay for right now."
- A card shows only what it is, its price, how it is paid (once, or per session) and, for a session, its date and
  whether it is online or in person. A 1:1 is titled "Therapy with <counsellor>" ("Therapy" if anonymous). A group, or
  a session of a per-session group, is titled by the group's name, with "Group therapy (started <date>)" under it; it
  never names any member or counsellor. So a guardian can pay for a members-only group they can't open, and learns
  nothing else about it. Paying does not let them into the group or its sessions. (M4 first showed only the start
  date for a group; M5 added the name, as the product owner decided.) The name is only on these cards: payment
  history, receipts and emails keep their nameless labels.
- Pay runs the usual checkout. The guardian comes back to the hub, which shows how it went.

### Who sees who paid

- The ward: "Paid by your guardian <name>" on `/payments`, with the amount and no receipt link (the receipt belongs to
  the payer). No "request a refund" button on their therapy page.
- The paying guardian: "For <ward name>" on their own `/payments`, with a receipt. Once they no longer count as the
  ward's guardian, the row says "For a former ward" and drops the names.
- The ward's other guardians (on the ward's payments page): "Paid by another guardian", no name.
- Counsellors, other members and organisations: nothing changes. Earnings pages, revenue pages, exports and rosters
  look the same whoever paid.
- Administrators: the refund requests list shows "Paid for <name>'s place" under the guardian who asked.
- "Your data" export: the ward's copy says `paidBy: "your guardian"` with the amount; the guardian's copy says
  `paidBy: "you", for: "your ward"` without naming the ward.

### Notices

- When a guardian's payment succeeds, the ward is told "Your guardian <name> paid <amount> for <what>", and the guardian
  gets a confirmation. Nobody else is told.
- When a refund of a payment made for the ward completes, the ward is told it went back to their guardian and that
  their access is unaffected.
- Emails use the receipt's nameless label (no counsellor's name). In-app entries are built from the live records each
  time, so a deleted account's name never lingers.
- On a server with simulated payments, emails start with "[Simulated]" and in-app entries say "Payments are simulated on
  this server: no money moved."

### Refunds

- Only the guardian who paid can ask for a refund, and it goes back to their card. The ward, other guardians and
  everyone else get 403. An administrator still approves every request.
- The paying guardian keeps this right after the guardianship ends or the ward turns 18 (it is their money; flagged
  for the product owner to revisit).
- A refund never removes access. The ward keeps their place.
- The guardian asks from their own `/payments` page: a row for a payment they made for someone else's place has
  "Request a refund" whenever the server would accept the request (paid, not refunded or being refunded, no request
  waiting). They write a reason of at least 10 characters and send it, and the row then says "Refund requested: waiting
  for an administrator's review." If their last request was declined, the row says "Your previous refund request was
  declined. You may request again." above the button, as the therapy page does. The form says the person they paid for
  keeps their access and, on a real payment, that the money goes back to the card or account they paid with. The
  ex-guardian still sees the button. The therapy page's refund control stays for
  its participants, and the ward's and other guardians' views have no refund control.

### Ask a guardian to pay (SCRUM-624)

- A minor with an active guardian sees "Ask a guardian to pay" next to their own Pay button: on the therapy page's
  Payment section, in the session dialog, and on the home page's payment banner (where a therapy with the strict
  payment gate sends them). Adults, minors without an active guardian, free or already-paid places, places an
  organisation covers and simulated places (where the ward's own "Continue" already unlocks it) don't show it.
- Pressing it notifies each active guardian who could pay for that place right now, in the notification centre and by
  email, linking to the ward's "Pay for ..." section of the Guardian Hub (`/guardian/wards#pay-for-<ward id>`). The
  in-app notice says what the pay card says (a group by its name, a 1:1 as "Therapy with <counsellor>"); the email
  never names the counsellor or the group.
- The button then reads "Asked your guardian" (also after a reload). One ask per place per 24 hours; at most five
  places a day per ward. When a guardian pays, the ward gets the usual "Your guardian ... paid for ..." notice.

## How to try it

1. Local Docker stack, seeded (`DatabaseSeeder` runs `GuardianPaysForWardDemoSeeder`). On an existing local database:
   `docker compose exec -u www-data php php artisan db:seed --class=GuardianPaysForWardDemoSeeder`.
2. Settings: `ORGANIZATIONS_ENABLED=true` in `.env.docker` for the organisation-covered ward (with it off, no retainer
   covers anyone, and that ward's therapy becomes a card too). `PAYMENTS_SIMULATED=true` is optional: every seeded
   therapy and group was marked as started while payments were simulated, so paying for them is simulated either way.
   After changing either, recreate the php and queue containers.
3. Use two browsers (or one normal and one private window): one for the guardian, one for the ward.

**Guardian (`guardpay_demo_guardian`):**

1. Open `/guardian/wards`. "Pay for Kojo" shows four cards: "Therapy with Dr. GuardPay Counsellor" (GHS 120.00 and GHS 60.00, paid
   once), "Guardian Pays Demo -- Members-only Group" (GHS 80.00, paid once) and "Guardian Pays Demo -- Per-session
   Group" with its session in three days (GHS 40.00, online). "Pay for Efua"
   says "Nothing to pay for right now."
2. In the wards' therapies on the same page, "Guardian Pays Demo -- Members-only Group" shows its name only, with no
   link: the guardian can't open it.
3. Press Pay on any card. The simulated checkout brings you back to the hub with "Your payment was successful.", and
   the card is gone.
4. `/payments` lists rows marked "For Kojo GuardPay", each with a receipt. Rows are titled by what was paid for, never
   by the therapy's own name: the seeded ones read "Therapy with Dr. GuardPay Counsellor", so tell them apart by
   amount. The GHS 100.00 row (and any card you just paid) has "Request a refund"; the GHS 90.00 row says "Refund
   requested: waiting for an administrator's review."
5. On the GHS 100.00 row, press "Request a refund", try a short reason (it asks for at least 10 characters), then write a
   longer one and send it. A notice says the request was sent, and the row now says it is waiting.
6. The ward's payments page (from the guardianship card on the hub) shows the same rows, read-only.

**Ward (`guardpay_demo_ward`):**

1. After the guardian pays, the bell has "Your guardian Adwoa GuardPay paid for ...".
2. `/payments` shows "Paid by your guardian Adwoa GuardPay" with the amount and no receipt link.
3. The paid therapy (or group) opens with full access, and there is no "request a refund" button, there or on
   `/payments`.
4. Open "Guardian Pays Demo -- Ask a Guardian" (`/therapies/<its id>`). Its strict payment gate sends you to the home
   page's payment banner, with "Pay now" and "Ask a guardian to pay". Press "Ask a guardian to pay": it turns into
   "Asked your guardian". In the guardian's browser the bell now has "Kojo GuardPay asked you to pay for their place",
   which opens the hub at "Pay for Kojo". The simulated places (the other cards) don't show the ask button.

**Administrator (`suspension_demo_admin`):**

1. `/administrator/refund-requests`, "Pending simulated refund requests": a request from Adwoa GuardPay, "Paid for Kojo
   GuardPay's place", GHS 90.00 ("Guardian Pays Demo -- Refund Requested": the admin list shows the therapy's name), and
   the one the guardian just sent. Approving it refunds the guardian (simulated); Kojo
   is told, and keeps access.

## What success looks like

- The guardian can pay for each card, and each paid card disappears.
- The ward gets access and a notice, and sees who paid.
- Counsellors and other members see no difference.
- The covered ward has nothing to pay.
- Refunds go only to the paying guardian and never remove access.

## Test data

Every account's password is `password`. Full list in `documentation/seeded-data.md`, "A guardian pays for their ward".

| Account | Use it for |
|---|---|
| `guardpay_demo_guardian` (Adwoa GuardPay) | The guardian. `/guardian/wards` (pay cards), `/payments` (who they paid for, and "Request a refund"). |
| `guardpay_demo_ward` (Kojo GuardPay, 15) | The ward with things to pay: "Guardian Pays Demo -- 1:1 To Pay" (GHS 120), "Guardian Pays Demo -- Ask a Guardian" (GHS 60, not simulated: shows "Ask a guardian to pay"), "Guardian Pays Demo -- Members-only Group" (GHS 80 a place), "Guardian Pays Demo -- Per-session Group" (GHS 40, a session in three days). Already paid by the guardian: "Guardian Pays Demo -- Paid By Guardian" (GHS 100, refundable) and "Guardian Pays Demo -- Refund Requested" (GHS 90, refund request pending). |
| `guardpay_demo_covered_ward` (Efua GuardPay, 14) | On "Guardian Pays Demo Organisation"'s retainer: "Guardian Pays Demo -- Organisation-covered Therapy" needs no payment. |
| `guardpay_demo_counsellor`, `guardpay_demo_org_counsellor` | The counsellors. Their earnings pages show the guardian's payments like any other. |
| `guardpay_demo_org_owner` | The organisation's owner. |
| `suspension_demo_admin` | An administrator for the refund request. |

Tests: `tests/Feature/GuardianPaysForWardTest.php`, `GuardianPaymentNoticesAndRefundsTest.php`,
`GuardianWardPayablesTest.php`, `GuardianRefundFromPaymentHistoryTest.php`, `GuardianPaysForWardSeederTest.php`;
JS: `tests/js/wardPayables.test.mjs`, `tests/js/paymentHistory.test.mjs`.
