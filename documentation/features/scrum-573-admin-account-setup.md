# Admin account setup: users, counsellors, guardianships and the log (SCRUM-573)

SCRUM-573 lets a **super administrator** set people up directly. On a server with no demo data (SCRUM-572), this is
how test parties are made. It covers creating an account, which is emailed an invite to set its own password; making
someone a verified counsellor; linking a guardian to a child; and an append-only log of all of it. It was built in
five milestones:

| Milestone | Ticket | What |
|---|---|---|
| M1 | SCRUM-574 | "Create user" (adults), account invites, "Resend invite", the `admin_account_setup_events` log table |
| M2 | SCRUM-575 | The people picker the forms use to find an existing account |
| M3 | SCRUM-576 | "Add counsellor" and "Verify now", including lifting a revocation |
| M4 | SCRUM-577 | People > Guardianships and "Link guardian" (a child's account is only ever made here) |
| M5 | SCRUM-578 | People > Account setup log, notices to the other super administrators |

Only super administrators can use these tools. Ordinary administrators see the Users, Counsellors and Guardianships
lists without the buttons. Every setup route answers them with a 403 before anything is validated, and the Account
setup log page answers them with a 403 too. Non-administrators are sent home, like on every admin page.

## Test data

Every seeded account below uses the password `password`, except `mr_robertamoah`, which uses `SUPER_PASSWORD` from
`.env.docker`. All of this is local only (`DatabaseSeeder`, never on a server). See `documentation/seeded-data.md`.

| Account | Use it for |
|---|---|
| `suspension_demo_admin` | **Super administrator.** Do everything below as this account. The seeded log rows are theirs. |
| `suspension_demo_normal_admin` | **Ordinary administrator.** Sees the lists but no setup buttons. The log answers 403, and it isn't in the sidebar. |
| `mr_robertamoah`, `involved_demo_super_admin` | The other super administrators. They receive the "another super administrator did this" notices. |
| `revoked_counsellor` | Dr. Revoked Renewal, revoked by `mr_robertamoah`. Use it to try "Verify now" on a revoked counsellor. |
| `lapsed_counsellor` | Dr. Lapsed Renewal, whose verification ended. Use it to try a plain "Verify now". |
| `paused_minor` | Jordan Avery, 15, with no guardian. Use them as the existing child in "Link guardian". |
| `no_dob_demo_user` | An account with no date of birth. As the child, it needs the "under 18" confirmation. |
| `accountsetup_demo_user`, `accountsetup_demo_counsellor`, `accountsetup_demo_guardian`, `accountsetup_demo_child` | Subjects of the seeded log rows (`AccountSetupLogDemoSeeder`). |

To add the seeded log rows to an existing local database (it needs `suspension_demo_admin`, and is skipped once
`accountsetup_demo_user` exists):
`docker compose exec -u www-data php php artisan db:seed --class=AccountSetupLogDemoSeeder`.

Emails are caught by Mailpit at **http://localhost:8027**. Notices also appear in each person's notification center
(the bell). Queued mail needs the `queue` container running.

## 1. Create user and invite (M1)

1. Sign in as `suspension_demo_admin` and open **Admin > People > Users** (`/administrator/users`).
2. Press **Create user**. Fill in the first and last name, an email such as `newperson@example.test`, a date of birth
   at least 18 years ago and, optionally, a username and country. Then press **Create and send invite**.
3. The confirmation reads the email address back. Press **Yes, create and send**.

**Expected:** the user appears in the list marked as waiting for their invite, with a **Resend invite** action.
Mailpit has one email, "Your TalkTherapy account is ready", with a link to `/invite/{token}`. The link works for 7 days.
Opening it lets the person set a password, which also verifies their email. They then sign in as normal. A used link,
or one older than 7 days, says to ask an administrator for a new one. Pressing **Resend invite** again within a
minute is refused with "wait a minute". An under-18 date of birth is refused, because a child's account is made only
through "Link guardian".

## 2. Add counsellor and Verify now (M3)

1. Open **Admin > People > Counsellors** (`/administrator/counsellors`) and press **Add counsellor**.
2. Choose **Has an account** and pick an adult who isn't a counsellor, or choose **New person** and fill in the
   Create user fields. Pick a profession, optionally add a phone number, and give a reason of 10 to 1000 characters.
3. Press **Verify as counsellor** (or **Create and verify** for a new person), then confirm with **Yes, verify them**
   (or **Yes, create and verify**).

**Expected:** the counsellor is verified for the usual period and the list shows them first. The person gets a
"you're a verified counsellor" notice, which never includes the reason. A new person also gets the invite email, and
can't take on clients until they have used it. The log gets `counsellor_created` and `counsellor_verified` rows, plus
`user_created` first for a new person.

**Verify now:** on `lapsed_counsellor`'s row, press **Verify now**, give a reason and confirm. They are verified again
and a `counsellor_verified` row is logged.

**Revoked counsellor:** on `revoked_counsellor`'s row, **Verify now** shows the revocation (date, who revoked it,
why). It needs the tick "I've read why this was revoked and want to lift it" before **Lift and verify** works. Without
the tick, the server refuses it. Once it's lifted, the log row is `revocation_lifted`, and the administrator who
revoked it (`mr_robertamoah`) gets "A revocation you made was lifted".

## 3. Guardianships list and Link guardian (M4)

1. Open **Admin > People > Guardianships** (`/administrator/guardianships`). Every administrator sees this list,
   20 rows a page, searchable by either person's name or username and filterable by the day the link was made.
   "Made by" says **Administration** for links made with this tool.
2. Press **Link guardian** (super administrators only). For the **child**, pick an existing under-18 account such as
   `paused_minor`, or choose **New account** and give a name and email. For the **guardian**, pick an adult or
   choose **New account** and fill in the Create user fields. Type the child's date of birth, which must be under 18,
   and a reason.
3. Press **Review link**, check the summary (it warns if the guardian hasn't used their invite yet), and press **Link
   guardian**.

**Expected:** the guardianship appears with "Made by: Administration". The child's date of birth is saved as
verified, and any pending date of birth change or age verification request of theirs is closed. A paused child, such
as `paused_minor`, is resumed. The child is told they have a guardian. The guardian, and the child's other guardians,
are told that TalkTherapy's administration made the link, without the administrator's name or reason. New accounts
get the invite email. The log gets one `guardian_linked` row with the date of birth before and after.

**Safeguarding checks:**
- An existing child with no date of birth (`no_dob_demo_user`) needs the tick confirming they are under 18.
- A child whose date of birth was already verified needs a tick to replace it with a different one.
- An adult is refused as the child.
- An administrator, a suspended account or the same person on both sides is refused.
- Linking the same pair twice is refused with "already a guardian of this child".

## 4. Account setup log (M5)

1. As `suspension_demo_admin`, open **Admin > People > Account setup log** (`/administrator/account-setup-log`).
2. The seeded rows show, newest first, 20 a page with numbered pages in the URL (`?page=2`):
   - "Guardian linked": Kwesi Setup, with guardian Efua Setup and "Date of birth: none → (date)". Its long reason is
     cut short, and **Show all** opens it.
   - "Counsellor verified" and "Counsellor profile created": Yaw Setup.
   - "Invite sent again" and "Account created": Abena Setup.
3. Try the filters. Each one changes the URL (`action`, `from`, `to`, `search`), and **Clear filters** resets them.
   - **Show:** one action, or "All".
   - **Done from / to:** a range of days, in UTC.
   - **Search:** the administrator's, the person's or the related person's name or username. For example, `Efua`
     finds the guardian link.

Each row shows when it happened, the action, the administrator, the person (plus the guardian for a guardian link, or
"Revoked by" for a lifted revocation) and the reason. The date of birth change is shown only for guardian links. IP
addresses, user agents and email addresses are never sent to the page. Rows can't be edited or deleted: the model and
the database both refuse it.

**Access:** `suspension_demo_normal_admin` doesn't have the item in the sidebar, and `/administrator/account-setup-log`
answers **403**. A non-administrator is sent home.

## 5. Notices to the other super administrators (M5)

When a super administrator does one of these, every **other** super administrator is told after it's saved:

| Action | Notice ("A ... was ...") |
|---|---|
| Add counsellor | "A counsellor was added and verified": *admin* made *person* a counsellor and verified them. |
| Verify now | "A counsellor was verified": *admin* verified *person* as a counsellor. |
| Verify now on a revoked counsellor | "A counsellor revocation was lifted". |
| Link guardian | "A guardian was linked": *admin* linked *guardian* as a guardian of *child*. |

Who gets it, and who doesn't:
- The administrator who did it isn't told.
- Ordinary administrators and suspended administrators aren't told.
- For a lifted revocation, a super administrator who made the revocation gets only their own "A revocation you made
  was lifted" notice, not this one as well.
- With no other super administrator (a server with just one), nobody is told and nothing is logged as an error.

The notification center entry names the people involved, and its link opens the Account setup log searched for the
person. The email links to the log without a search. For a guardian link, the email names nobody: it says only "A
super administrator linked a guardian to a child's account." This keeps a child's name out of email. Neither the email
nor the entry includes a date of birth, an email address or the reason. Creating an account and resending an invite
send no notice to administrators.

**To try it:**
1. As `suspension_demo_admin`, link a guardian to `paused_minor`.
2. In Mailpit, check that `mr_robertamoah` and `involved_demo_super_admin` each received "A guardian was linked", which names no one.
3. Check that `suspension_demo_normal_admin` and `suspension_demo_admin` received nothing.
4. Sign in as `mr_robertamoah`. The bell has the same notice, naming the admin, guardian and child, and its link opens the log
   filtered to the child.

## Where things are

- Controllers: `AdminAccountSetupController` (the setup actions), `AdminAccountSetupLogController` (the log page),
  `AdminPeoplePickerController`, `Auth\AcceptInviteController`.
- Service: `AdminAccountSetupService`. Actions: `app/Actions/AccountSetup/*`.
- Validation: `AdminCreateUserRequest`, `AdminAddCounsellorRequest`, `AdminLinkGuardianRequest`. The new-person rules
  are shared in `App\Support\NewPersonRules`, and their values come from `Http\Requests\Concerns\TakesNewPerson`.
- Notices: `AccountInviteNotification`, `CounsellorVerifiedByAdminNotification`,
  `CounsellorRevocationLiftedAdminNotification`, `GuardianLinkedByAdminNotification`,
  `GuardianshipEstablishedNotification` (with `byAdministration`), and `AccountSetupAdminNotification`.
- Pages: `Admin/People/Users.vue`, `Admin/People/Counsellors.vue`, `Admin/People/Guardianships.vue`,
  `Admin/AccountSetupLog.vue`.
- Tests: `tests/Feature/AdminAccountSetup/*`.
- Decisions: `documentation/decision-log.md` (SCRUM-574 to SCRUM-578).
