# Wording and translation pass (SCRUM-525, UI-16)

## What changed

- **Empty states have a next step.** Each empty list now has a link or button that leads somewhere, and only offers what the viewer can already do:
  - **Home** (`/`): "Your recent therapies" → *Start a therapy* (opens the individual form). "Your recent group therapies" → *Find a group* (`/therapies/public`) and *Start a group*. The empty public lists → *Start a therapy* / *Start a group* if signed in, *Sign up to start one* for guests. Posts → *Write the first post*, only for people who can post.
  - **Therapies** (`/therapies`): sections are "As a counsellor", "Your wards' therapies" and "Your therapies" ("as a user" now says "as a client"). Counsellor lists → *Browse public therapies* / *Find a group* and *Start a group*. Ward lists → *Go to your wards*. Client lists → *Start a therapy*, *Find a group* and *Start a group*.
  - **My sessions** (`/my-sessions`): *Go to your therapies*.
  - **Therapy page**: an empty Sessions card offers *Create session* (counsellor) or *Propose a time* (client with a counsellor). An empty Topics card offers *Open chat*, because topics are added in the chat. An empty Discussions card offers *Create discussion*. The cards use the same rules as the header (`Support/therapyActions.js` `emptyListActions`), so an ended therapy, a visitor or an administrator gets no button.
  - **Discussion chat**: "No messages yet. Write the first one below." (just "No messages yet." if you can't post).
  - **Journal**: *Write your first entry* jumps to the form.
- **Wording:** sentence case and plain labels. "start session for you" / "end session for you" / "show message box" are now *Start session* / *End session* / *Open chat*. The status bar and its end-session confirmation say the same. Typos fixed: "no sesssions", "no … as at now.", `text-gray-60`, "Guilded Tour", "you cannot only update a pending session". The account menu, footer and Contact us dialog are in sentence case ("Counsellor settings", "Your payments", "Log out", "Quick links"…). The shared confirm/cancel/copy/edit labels start with a capital. Loading text is grey and reads "Loading…" instead of a green "getting …". The "..." more buttons are real buttons that say *Show more*.
- **Translation:** none of these files has English typed into it any more. Each is in the raw-text lint's ENFORCED list (`tests/js/rawTextLint.test.mjs`):
  - Home → `home.*`.
  - Therapies page → `therapies.*`.
  - UnifiedTherapy, TherapyChat and the invitation-link panel → `therapy.*` (`head`, `links`, `assistance`, `session_dialog`, `session_actions`, `end_dialog`, `alerts`, `chat.*`).
  - Discussion chat → `discussions.*`.
  - SessionBadge and SessionFormModal → `sessions.*`.
  - Individual and group therapy forms → `therapy_forms.*`. `Support/therapyForm.js` now returns a problem code, which the forms put into words.
  - Preferences → `preferences.*`.
  - Journal → `journal.*`.
  - Urgent help chat → `safety.chat.*`. It is safety wording, so another language shows it in English until that language is reviewed.
  - The counsellor calendar (translated by SCRUM-521) is now enforced too.
- **Housekeeping:**
  - All `console.log` calls are gone from `resources/js`. Failures go to `console.error`, and a node test keeps it that way.
  - The unused `Components/AuthenticatedLayout.vue` is deleted.
  - The local money and date helpers are gone: `Organization/PaymentInstrument`, `Counsellor/Dashboard`, `Profile/YourData`, `Organization/Reconciliation`, `CounsellorPayoutsSection`, and the admin `OrganizationBilling`, `Payouts`, `People/OrganizationShow` and `RefundRequests`. They now use `Support/format.js`, with new `formatMoneyOrDash` (`--` when the amount or currency is missing) and `formatTime`; signed-in pages call them through `useFormat()`. English output is unchanged (`tests/js/wordingPass.test.mjs` compares them with the old copies). The help chat and the journal also use these helpers.

## How to spot-check

Seed as usual. Every account's password is `password` (see `documentation/seeded-data.md`).

### Test data
- `deletable_counsellor` has no therapies, sessions, affiliations or journal entries. Use it to see the empty Home lists, every empty Therapies section, empty *My sessions* and the empty Journal.
- `your_data_demo` has therapies, journal entries and a help chat. Use it for the filled-in pages, *Your data*'s money and dates, and the journal's day cards.
- `payment_demo_counsellor` / `payment_demo_client`: open their therapies to see the session dialog's *Start session* / *End session* / *Open chat*. For the empty Sessions card, create a new therapy as any client.
- `org_demo_admin`: `/organizations/1/payment-instrument` and the reconciliation page show amounts in the same `GHS 12.34` form as before.

Expected: no lowercase or Title Case labels on these pages, every empty list has a next step, and money and dates look exactly as before.
