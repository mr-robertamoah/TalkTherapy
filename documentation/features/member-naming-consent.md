# Members named only with their consent (SCRUM-535, P7 of epic SCRUM-509)

A sponsoring organisation's payment history -- its reconciliation page (`/organizations/{id}/reconciliation`), the two
CSV downloads and each settled invoice's PDF -- used to call every member "Member". Now a member can let the
organisation see their name on what it pays for. It is **off by default**, and the member can turn it off at any time;
it takes effect straight away, exports included.

## What was built

| Piece | Where | What it does |
| --- | --- | --- |
| Consent | `organization_members.name_shared_with_org_at` (migration `2026_12_25_000000_...`), `OrganizationMember::sharesNameWithOrganization()` / `canTurnOnNameSharing()` | When the member consented, or null (never named). Per membership, so per organisation. Cleared when an ended membership is rejoined. |
| Anonymity snapshot | `transactions.member_anonymous`, `organization_invoice_lines.member_anonymous` (migration `2026_12_27_000000_...`) | Set when the row is written (`ChargeOrganizationForModelAction`, `RecordOrganizationInvoiceLineForSessionAction`, via `OrganizationReconciliationMemberLabel::isAnonymousIn()`). Defaults to true, so existing rows are never named. |
| Toggle | My Organizations -> My Memberships (`MyMembershipsSection.vue`) | A checkbox per membership: "Let {organisation} see my name on what it pays for", with a line saying what the organisation will see. Shown when it can be turned on (an adult's active membership of an organisation that still exists) or while it is on (to turn it off; a deleted organisation's has its own wording). A minor's active membership says only adults can turn it on. |
| Endpoint | `POST /organization-members/{organizationMemberId}/name-sharing` (`organization_members.name_sharing`), `OrganizationMemberController::nameSharing`, `ChangeOrganizationMemberNameSharingAction` | Body `share` (boolean). The membership's own member only: anyone else -- the organisation's admins included -- and a missing id get the same 404. Turning on needs an adult and an active membership of an organisation that still exists (422 otherwise); off always works. CSRF-protected web route, throttled at 10 a minute. An actual change is logged (`Log::notice`). Returns the membership (`MyOrganizationMembershipResource`, with `nameSharedWithOrganization`, `canShareName` and `nameSharingMinor`). |
| Label | `App\Support\OrganizationReconciliationMemberLabel` | Still the one place that words a member. `loadForCharges()` / `loadForInvoices()` batch-load consents (and the subjects they need) for a page's rows (called by `GetOrganizationFinancedTransactionsAction` and `GetOrganizationRetainerInvoicesAction`, and the PDF via `loadRow()`); the name is kept in a private WeakMap, never on the model; `one($row)` gives the name or "Member"; `several()` still gives "Members". |

### When a member is named

On a charge or an invoice line, only if **all** of these hold:

- the member consented to **the organisation this row is billed to** (consent to another organisation doesn't count);
- the member wasn't anonymous in what was paid for, **either when the row was written** (`member_anonymous`, a snapshot
  on the charge or invoice line; rows from before it existed count as anonymous) **or now**: not an anonymous therapy
  (or a session of one), not an anonymous group, not a group the member joined anonymously, and not a group they have
  no (active) membership row in;
- they are an adult, and their account still has a name (not anonymised or deleted).

Then the row shows their **display name** (`User::name`: first, last and other names) -- never their username or email.

### What never changes

- An invoice row says "Members": no names, no count.
- No therapy or session names, stories, notes or refund reasons, ever (rows say "Therapy with {counsellor}" and
  "Session on {date}").
- Only the organisation's owners and admins see any of it; another organisation's admin, a member or anyone else is
  refused, as before.

## How to try it

1. Sign in as `org_recon_demo_owner` / `password`. Open My Organizations -> "Reconciliation Demo Collective" -> open
   dashboard -> **billing reconciliation**.
   - Financed Sessions: rows for `org_recon_demo_member_two` say **Recon Member2** in the Member column; every other
     row says "Member". The newest paid GHS 75.00 row ("Therapy with Dr. Recon Kofi", 4 days ago) is member two's
     **anonymous** therapy: it says "Member".
   - Retainer Invoices: invoice rows say "Members". Expand the one settled two months ago: member two's session says
     "Recon Member2", the others "Member".
   - **Download CSV** on either list, and **PDF** on a paid invoice: the same names, nothing more.
2. Sign out, sign in as `org_recon_demo_member_two` / `password`, open **My Organizations**. Under My Memberships,
   "Let Reconciliation Demo Collective see my name on what it pays for" is ticked. Untick it: "Reconciliation Demo
   Collective no longer sees your name on what it pays for." The help line under it says what the organisation sees:
   your name next to each payment it makes for you, past ones included, with the counsellor and date.
3. Sign back in as `org_recon_demo_owner` and reload the reconciliation page, or download the CSV/PDF again: every row
   says "Member".
4. As `org_recon_demo_member` (no consent), tick the box for the Collective: their rows now show "Recon Member1".
5. `org_recon_demo_other_owner` still can't open the Collective's page, CSVs or PDFs.

## Test data

Seeded by `OrganizationReconciliationDemoSeeder` (called from `DatabaseSeeder`; see `documentation/seeded-data.md`).
Password `password` for each.

- `org_recon_demo_owner`, `org_recon_demo_admin`: the organisation's owner and admin -- they see the names.
- `org_recon_demo_member_two` ("Recon Member2"): **consented**; one of their charges is for an anonymous therapy and
  still says "Member".
- `org_recon_demo_member`, `org_recon_demo_member_three`: not consented -- "Member".
- `org_recon_demo_other_owner`: another organisation's owner -- refused.

To add the consent, the anonymous charge and the anonymity snapshots to an existing local database:
`docker compose exec -u www-data php php artisan migrate` then
`docker compose exec -u www-data php php artisan db:seed --class=OrganizationReconciliationDemoSeeder` (the rest of the
demo is skipped if it exists; this part is added if missing).

## Tests

`tests/Feature/OrganizationMemberNamingConsentTest.php`:

- the toggle: off by default, on, on again keeps its time, off; only the member (owner, another user and a missing id
  get 404; a guest 401; a bad value 422); an ended membership, or one of a deleted organisation, can turn it off but not
  on; a minor can't turn it on and is never named even with a consent on record; rejoining clears it; only an actual
  change is logged; the rate limit; the route is in the web (CSRF) and auth groups;
- the snapshot: a therapy anonymous when charged and made non-anonymous later, and a group left anonymously and
  rejoined named, still say "Member" on the old rows (a new row after rejoining is named); a row with the column's
  default is never named; the live rule still applies over a snapshot;
- a row the label wasn't loaded for is "Member", and nothing about the member is put on the model; a deleted
  (soft-deleted) account is never named; a charge for a session of an anonymous group;
- consent off, on and withdrawn, each checked on the page JSON, both CSVs and the PDF (withdrawing shows at once,
  including on the JSON list);
- an anonymous therapy (a charge, a session charge and an invoice line), an anonymous group, a group joined
  anonymously, a group with no membership row;
- consent on one organisation doesn't name the member to another; another organisation's admin sees nothing; an
  anonymised account is never named; no username, email, therapy/session name or story anywhere;
- the query count doesn't grow with the rows (therapy, group and session charges, invoice lines).

`tests/Unit/ChargeOrganizationForModelActionTest.php` and `tests/Unit/RecordOrganizationInvoiceLineForGroupSessionTest.php`
check the snapshot is written.

`tests/Feature/OrganizationReconciliationExportsTest.php`'s seeder test checks the seeded consent and anonymous charge.
