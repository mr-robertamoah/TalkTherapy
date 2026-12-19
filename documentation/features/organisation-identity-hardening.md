# Organisation identity hardening (SCRUM-553)

Follow-up to the SCRUM-544 (P8-4) security review. It must be in place before `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED`
is switched on in production. A platform administrator approves an organisation's payout account by checking
Paystack's account name against the organisation's legal name. Before this change, any organisation admin could change
that legal name after verification without anyone being told. An admin who had taken over an organisation could
rename it to match a personal account.

## What was built

1. **Only an owner changes the legal identity.** The legal name and registration number are owner-only, on every
   organisation, verified or not. Admins can still edit the rest of the profile. The edit form sends every field, so
   sending the current value again doesn't count as a change. A non-owner gets "Only an owner can change the
   organisation's legal name or registration number." (403, `errors.alert`), and nothing in that save is applied. The
   form disables both fields for non-owners and warns owners of a verified organisation what a change does. The update
   locks the organisation's row first and checks the owner rule again under that lock.
   - **On a verified organisation**, a change by an owner:
     - sends an APPROVED or PENDING_REVIEW payout account back to PENDING_REVIEW with a new revision. A review page
       opened before the change is refused (409). Payouts are held until it is approved again
       (`GetOrganizationPayoutHoldAction`: not approved). A payout already queued is refused too, because
       `ProcessOrganizationPayoutJob` checks the status and the revision again under the same locks. A REJECTED account
       stays rejected.
     - records an append-only `identity_changed` event in `organization_payout_account_events`, with the old and new
       values in `reason` and the new legal name in `legal_name`. It also includes the account snapshot when there is an
       account.
     - notifies every owner and admin (`OrganizationIdentityChangedNotification`, in-app and email, always sent). It also
       emails every contact address the organisation has had in the last 30 days (point 4), skipping any address that
       already belongs to someone notified.
     - tells the platform administrators that the account is waiting for review again, unless it was already waiting.
   - **On an unverified organisation**, only the owner rule applies. Nothing is recorded or announced unless an account
     had to be sent back.
   - The organisation creation form also sets these fields, but the creator is always the owner, so the rule holds there
     too. No other path writes them: platform admin tools only read them, and the verification request keeps its own
     snapshot.
2. **Owner and admin changes.** `organization_admin_events` is a new append-only table with database triggers. It
   records every owner or admin added, removed, or moved to a different role, and who did it. Creating an organisation
   records its first owner. **The history starts with this change. Nothing is backfilled**, because the pivot never kept
   any history.
     An owner or admin's account being deleted, by themselves or by a super administrator, counts as a removal.
     created_at is never mass-assigned, and on MySQL a trigger sets it from the database clock, so a row can't be
     backdated.
   - The admin review row now has a **Checks** column. It lists owner and admin changes since the account was last
     approved, or since the organisation was verified, and never fewer than the last 90 days ("since …"). Removals and
     demotions are shown in red.
   - **72-hour lock:** after an owner or admin is removed, or an owner is demoted, the payout account can't be added or
     changed for 72 hours. The message gives the time when the owner can try again, as "21 Dec 2026, 09:04 UTC". The
     dashboard section shows the same wording and hides the button. Adding someone or promoting an admin doesn't start
     the lock.
   - **Effect on the payout account (security review M1):** a removal or demotion also sends an APPROVED or
     PENDING_REVIEW account back for review, with a new revision and a `roster_changed` event. Platform admins can't
     approve it while the 72-hour lock is on, or if any removal or demotion happened after the account was submitted.
     An owner has to submit it again after the lock. Rejecting it is always possible.
   - **Who is told (M2):** the person affected, every remaining owner and admin, and every contact email of the last 30
     days (`OrganizationRosterChangedNotification`, always sent). The message names the role, not the person, says
     until when (UTC) the payout account is frozen, and how to reach support.
3. **Shared Paystack account.** The Checks column also flags "also used by N other organisation(s)" and "also used by N
   counsellor(s)". These are counts only. Nothing about the other party is sent to the page: no name, no account
   details, no link.
   - **How accounts are matched:** a new `recipient_fingerprint` column on `organization_payout_accounts` and
     `counsellor_payout_accounts` holds an HMAC-SHA256 hash of the bank or provider code and the full account number.
     The key is derived from APP_KEY (`App\Support\PayoutRecipientFingerprint`). It is set on every new or changed
     destination. It is hashed from the bank code and account number in Paystack's registered recipient details, which
     the backfill reads back too, with a fallback to what was typed. The full number is still never stored. Matching on
     the same Paystack `recipient_code` also counts, which covers older rows. The counsellor model hides both columns.
   - **Backfill:** older rows get a fingerprint from `php artisan payouts:backfill-recipient-fingerprints`, which asks
     Paystack for each recipient's details.
     - It runs in chunks and can be run again safely. It never changes `updated_at` and never logs or stores the details.
     - On a 429 it backs off exponentially (capped at 30 s) and retries. After 3 rows in a row stay throttled, it stops.
     - It reports how many rows it filled, skipped, found with no recipient code, and left throttled. It exits non-zero
       if any row wasn't filled.
     - Options: `--dry-run`, `--chunk`, `--sleep`, `--backoff`, `--retries`, and `--refresh` after an APP_KEY rotation.
       See the production checklist.
4. **Contact email (security review M3).** Any admin can still change it, but never silently.
   - Each change is recorded in `organization_contact_email_events` (append-only).
   - The previous address and every owner are told (`OrganizationContactEmailChangedNotification`).
   - For 30 days, security notices also go to every address the organisation has had: identity changes, payout account
     added or changed, and roster removals (`Organization::recentContactEmails()`).
   - An address is skipped only when it is the **verified** email of someone already notified by account. An unverified
     account using the contact address can't silence it.
   - A **former** address only hears that the payout account was changed, without any account details
     (`OrganizationPayoutAccountChangedForFormerContactNotification`).
5. **Failed organisation payouts are emailed to platform administrators.** This was added to the same PR at the user's
   request. When an organisation payout fails, two administrators are emailed, never one who helps run that
   organisation (`GetPayoutFailureAdminsAction`, which is shared with counsellor payouts and never picks the counsellor
   being paid). It is `OrganizationPayoutFailedAdminNotification`: email only, sent after commit. The failure reason is
   stripped of control characters and cut to 200 characters. The email gives:
   - the organisation, the amount, the reference and the reason
   - how much went back to the balance and how much was reversed (refunded payments)
   - whether the organisation's people were told
   - what to do: start the payout again for a temporary failure; for an account problem, reject the payout account
     with a reason so an owner adds a new one. It links to Payouts -> Organisation payouts, filtered to failed.

   This email is sent only by the call that recorded the failure, so a repeated webhook doesn't send it twice. A payout
   the job refused to send because of a hold or a refund is not emailed, because those are expected; a line is logged
   instead. A payout refused because the account changed **is** emailed.

## Migrations

- `2027_01_01_000001_create_organization_admin_events_table`: a new table plus the triggers `oade_no_update` and
  `oade_no_delete`. Creating it is online. On MySQL with binary logging it needs `log_bin_trust_function_creators=1`,
  as the other append-only tables do. The migration can be rolled back.
- `2027_01_01_000002_add_recipient_fingerprint_to_payout_accounts_tables`: a nullable `char(64)` column (an INSTANT
  change), then a secondary index built in place. These are two separate statements, so the table is never rebuilt.
  The migration can be rolled back.
- `2027_01_01_000003_create_organization_contact_email_events_table`: a new append-only table with the triggers
  `ocee_no_update` and `ocee_no_delete`. On MySQL it also adds BEFORE INSERT triggers (`oade_created_at`,
  `ocee_created_at`) that never let a row be dated earlier than the database's now. Online and reversible.
- All three must have run before `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` is turned on. After deploying, run
  `php artisan payouts:backfill-recipient-fingerprints --dry-run`, then run it without `--dry-run`.
  - Run it on the production host, with the production APP_KEY and the live Paystack key.
  - It exits non-zero while any row is skipped; re-run it until it exits 0.
  - See `documentation/operations/production-checklist.md`, `README.md` and `docker/prod/README.md`.

## How to try it

1. Set `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true` in `.env.docker`, then run
   `docker compose up -d --force-recreate php queue`.
2. Run `docker compose exec -u www-data php php artisan migrate`, then
   `docker compose exec -u www-data php php artisan db:seed --class=OrganizationIdentityHardeningDemoSeeder`.
3. **Owner-only legal identity:** log in as `orgidentity_demo_admin` / `password` and open **"Identity Demo Organisation --
   Approved"**, then **edit profile**. The legal name and registration number are greyed out and labelled "Only an owner
   can change ...". Change the description and save: it works.
4. **Back to review:** log in as `orgidentity_demo_owner` / `password` on the same organisation and **edit profile**. An amber
   note explains what a change does. Change the legal name and save. The **Payout account** section now says "Waiting
   for review". The bell, and Mailpit at http://localhost:8027, show "An organisation's legal details were changed" for
   the owner and the admin. Mailpit also has the email sent to the organisation's contact address. On
   **Administrator -> Payouts -> Payout accounts**, the organisation is back in the list, and the legal name is flagged as
   "changed since verification".
5. **Roster history and the 72-hour lock:** still as the owner, open **"Identity Demo Organisation -- Roster"**.
   - The Payout account section says the account can't be changed until 72 hours after seeding, shown as e.g.
     "21 Dec 2026, 09:04 UTC". There is no Change button.
   - As the super admin (`mr_robertamoah`), the Roster row's **Checks** column lists "OrgIdentity Removed (admin)
     removed by OrgIdentity Owner" in red, plus the "added" lines. **approve** is disabled, with the reason given.
   - To see the live flow: as the owner on **"-- Approved"**, remove `orgidentity_demo_admin`. The account goes back
     to "Waiting for review". The removed admin, the owner and the contact email get "An organisation's owners or
     admins changed" (bell and Mailpit).
6. **Contact email:** as `orgidentity_demo_admin`, change the contact email of **"-- Shared"**. The owner (bell and
   Mailpit) and the previous address (Mailpit) are told.
7. **Shared account:** the **"Identity Demo Organisation -- Shared"** row shows the red pill "also used by 1 counsellor".
   Nothing about the counsellor appears on the page.
8. **Failed payout email:** with `orgpayouts_demo_owner`, withdraw from "Organisation Payouts Demo Clinic -- Ready".
   There is no Paystack key locally, so the payout fails. Mailpit then has "An organisation payout failed" for up to two
   platform admins.

At 390 px the review row stacks, and Checks shows under its label.

## Test data

Seeded by `OrganizationIdentityHardeningDemoSeeder` (local and testing only; skipped once `orgidentity_demo_owner`
exists). All passwords are `password`. See `documentation/seeded-data.md`.

- `orgidentity_demo_owner`: owner of all three organisations.
- `orgidentity_demo_admin`: ADMIN (not owner) of all three.
- `orgidentity_demo_removed`: an admin removed from the Roster organisation at seeding time.
- `orgidentity_demo_counsellor`: a counsellor whose payout account matches the Shared organisation's account.
- **"Identity Demo Organisation -- Roster"**: PENDING_REVIEW account, recent removal, 72-hour lock active.
- **"Identity Demo Organisation -- Shared"**: PENDING_REVIEW account shared with the counsellor.
- **"Identity Demo Organisation -- Approved"**: APPROVED account, usable. Change the legal name here.

Tests: `tests/Feature/OrganizationIdentityHardeningTest.php`, and the failure-email tests at the end of
`tests/Feature/OrganizationPayoutTest.php`.
