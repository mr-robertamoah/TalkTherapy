# Admin organisation page, and reasons on verification rejections (SCRUM-526, UI-17)

## What was built

- **Admin > People > Organisations** (`/administrator/organizations`, route `administrator.organizations`): every
  organisation, newest first with the ones **waiting to be verified at the top**. Search (`?search=`, at least two
  characters) matches the name, the legal name or the registration number. A filter row (`?status=`): *All*,
  *Waiting for verification*, *Verified*, *Not verified*. Each row: name (a link) and legal name, registration number,
  a verification pill (waiting / verified / not verified), a billing pill (suspended / failed invoice / in good
  standing), created date, and **Review** (waiting) or **Open**. 15 a page, numbered pages.
- **An organisation's page** (`/administrator/organizations/{id}`, `administrator.organizations.show`):
  - **Verification** -- while a request waits: **Approve** (confirmed: it becomes verified) and **Reject** (confirmed,
    with a **required reason**, max 1000 characters, that the organisation's admins will see). Below, every
    verification request it sent: status, sent and answered dates, which administrator answered (name and username),
    what it submitted (legal name, registration number) and a rejection's reason.
  - **Legal details** -- legal name, registration number.
  - **Profile** -- description, contact email and phone, kind (provides counsellors / pays for members), created,
    active members and counsellors.
  - **Admins** -- the people who run it, by name and username only (no email, dob, gender or country), owner or admin.
  - **Billing** -- suspended since / not, the suspension's reason, payment method on file or missing, the latest
    failed invoice; when there's something to resolve, a link to **Organisation billing** searched for it.
- **Linked from** the "Requests to resolve" queue (the organisation-verification type's own page is now
  *Open organisations*, and the overview's to-do count goes there), from each organisation-verification request
  card (an admin sees **Review organisation** instead of accept/reject -- the decision is made on the page), and from
  each row's name on **Organisation billing**.
- **Sidebar badge**: People > **Organisations** shows how many organisations wait to be verified (the same cached
  admin count the overview uses, `organizationVerifications`, through `GET /administrator/badges`).
- **A reason for every verification rejection.** Rejecting a **counsellor's** or an **organisation's** verification
  now requires a reason (`Request::REJECTION_REASON_REQUIRED`), checked before anything is written and again under
  the request's lock (422 "A reason is required to reject a verification request."; blank or > 1000 characters is
  refused). It's stored on the request (`data.rejectionReason`) and:
  - shown on the request to the one who asked (their Requests list; `rejectionReason` on `RequestResource` /
    `OrganizationRequestResource`) and to administrators (the counsellor verification list and dialog, the
    organisation's page);
  - sent to them: the counsellor gets *"Your verification request was not approved"*, each owner and admin of the
    organisation gets *"Your organisation's verification was not approved"* -- in the notification bell and, with a
    verified email, by email. Both are always sent (not switchable). The reason goes into the email through
    `MailText::inline` (it can't become a heading, a list or a link). The administrator's name is never in them.
  - On the counsellor verification page, **reject** opens a confirmation asking for the reason.

## Who can do it

Platform **administrators** (normal or super) -- the same rule as the queue, where every administrator reviews
verifications. The `admin` route middleware refuses anyone else (sent home with "You are not authorized to visit this
page."; a guest is sent to sign in); the controller checks again, and so do the actions
(`EnsureCanReviewOrganizationsAction`, a 403). An organisation's own owner is refused like anyone else. Answering goes
through the existing `requests.respond` (`EnsureUserCanRespondToRequestAction`): a non-admin, the owner included, is
refused (422). Nothing is mass-assigned; the page is read-only apart from that.

## How to try it

Test data (see `documentation/seeded-data.md`, "Admin organisation page and rejection reasons"), password `password`:

1. Sign in as the super admin `mr_robertamoah`. The sidebar's People > **Organisations** has a badge (at least 2).
2. Open it. "Reject Demo Organisation" and "Verify Demo Organisation" are at the top, *waiting*. Search `REG-REJECT`
   -- just one. Try the *Verified* filter.
3. Open **Verify Demo Organisation** -> legal details are shown -> **Approve** -> confirm. The pill turns *verified*,
   the badge drops by one.
4. Open **Reject Demo Organisation** -> **Reject** -> try confirming with no reason (refused, the dialog says so) ->
   type a reason -> confirm. The history shows *rejected*, your name and the reason.
5. Sign in as `org_review_owner`: the bell has *"Your organisation's verification was not approved"* with the reason;
   Mailpit (http://localhost:8027) has the email. (`org_review_admin` got the same.)
6. "Rejected Demo Organisation" shows an already rejected request with its reason.
7. Requests to resolve: an organisation verification card shows **Review organisation** (opens the page); the
   *Open organisations* link is there too. Organisation billing: each organisation's name links to its page.
8. Counsellor verification: `admin_area_verify_counsellor`'s request -> **Review** -> **reject** asks for a reason;
   after rejecting, the dialog and the counsellor's own Requests show it, and the counsellor gets the notification and
   email.
9. As `org_review_owner` (not an administrator), visit `/administrator/organizations` -- sent home with the message.

At 390px the list becomes stacked labelled cards and the page's sections stack; every action is at least 44px tall.

## Notes

- An organisation has no way to ask again after a rejection (there was none before either); the email asks them to
  contact the team. A follow-up would add "ask again" on the organisation's dashboard.
- Accepting needs no reason, and nobody is notified of an approval (unchanged).
