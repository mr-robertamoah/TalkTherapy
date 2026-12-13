# Therapy page layout: the main task first (SCRUM-515, UI-6)

## What was built

The therapy page (`UnifiedTherapy`, which serves both `/therapies/{id}` and `/group-therapies/{id}`) was reorganised so
that the main task is on the first screen of a phone and nothing scrolls sideways.

**From top to bottom:**

1. **Header**: the therapy's name and the help "?". Below them:
   - a status chip: Active, Paused (a missing guardian), Ended, or Waiting for a counsellor (not started and no
     counsellor yet);
   - Free or Paid;
   - the Sponsored badge, shown to the client only, as before;
   - "Group therapy" on a group;
   - "Created about 1 month ago". This replaces the stray ". about 1 month ago".

   Then the actions (`TherapyActions`):
   - "Open chat", for every participant;
   - one role action;
   - a "⋯ More" menu.

   An ended therapy gets a one-line note under the header.
2. **Session status bar** (SCRUM-514), when there is an active session or discussion.
3. **The paused explanation** (`TherapyPausedBanner`), when the viewer or the client is paused or a group has paused
   members. It is directly under the actions it explains.
4. **The session-time proposal** (1:1, when one is waiting).
5. **"Upcoming and recent sessions"** and **"Topics"**: two compact cards, side by side from `lg` and stacked on a phone.
   Each one lists its items vertically. Each session's "show details" opens it. Counsellors also get **"Discussions"**,
   two columns wide, with a "Show more discussions" button.
6. **"About this therapy"** ("About this group"): collapsible sections in place of the old tabs:
   - Background story / About
   - Participants
   - Details
   - Payment (paid only)
   - Video consent (a minor's 1:1 only)
   - Other details
   - Stats
   - Chat history (only for people who aren't participants; participants use the header's "Open chat")

   Each one is a heading button with `aria-expanded`/`aria-controls`, and several can be open at once. A section's
   content renders only while it is open, as each tab's did only while active.
7. Check-ins, the safety flag, notes export, recordings and the guardian's offer controls are unchanged cards. They are
   followed by likes and comments on public therapies.

### Actions by role

| Who | Buttons | "⋯ More" |
|---|---|---|
| Client, 1:1 with a counsellor | Open chat, Propose a time* | Edit therapy*, Make a report, End therapy*, Delete therapy* |
| Client, 1:1 with no counsellor | Open chat, Request a counsellor (never Propose a time: there is no one to propose to) | Edit therapy, Make a report, Delete therapy |
| Counsellor, 1:1 | Open chat, Create session* | Propose a time*, Create discussion, Make a report, End therapy* |
| Group creator (user) | Open chat, Request a counsellor (no counsellor yet) | Edit group therapy*, Make a report, End group therapy*, Delete group therapy* |
| Group counsellor | Open chat, Create session* | Create discussion, Make a report |
| Group member | Open chat | Make a report, Leave group |
| Counsellor not on it, who may offer (a 1:1 with no counsellor, or a group whose card offers) | Offer to help | none |
| Not in the group | Join group (also from an invitation link) | none |
| Administrator outside the therapy | none | Delete therapy / Delete group therapy |

`*` means the action follows its existing condition:
- no new sessions, proposals or edits while paused;
- creating or proposing only while sessions are left;
- proposing only with no active session and no pending proposal;
- ending or deleting not while in session;
- ending only once a session has been held.

Nothing is offered on an ended therapy except Open chat and Make a report (and an administrator's Delete).

The destructive items (End, Leave, Delete) sit under a rule in More, and each one asks first through `ConfirmDialog`.
Delete keeps the administrator's "also delete recordings now" checkbox. "Make a report" opens the report form with no
confirmation.

### Components

- `Components/ActionMenu.vue` (new): the accessible "⋯" menu button. Enter, Space or Down opens it on the first item, and
  Up opens it on the last. Up, Down, Home and End move between items. Escape closes it and returns focus to the button.
  Tab or a click elsewhere closes it. Both this page's "More" and `SessionStatusBar`'s menu use it.
- `Components/DisclosureSection.vue` (new): one collapsible section; content renders only while open.
- `Support/therapyActions.js` (new): the action policy as a pure function, `therapyActions()` → `{ primary, menu }`, and
  the chip's `therapyState()`. Tested in `tests/js/therapyActions.test.mjs`.
- `TherapyActions.vue` (rewritten): names and wires the policy's keys: the header's buttons and More menu.
- `TherapyInformation.vue`: the disclosures.
- `TherapyRecentSections.vue` and `TherapyDiscussions.vue`: the compact cards.

## How to try it

Run `docker compose up -d`, then open http://localhost:8000 in a window 390px wide (device toolbar, iPhone 12/13/14).
Every password is `password`. Find a therapy's id from the home page lists, or with:
`docker compose exec -u www-data -e HOME=/tmp php php artisan tinker --execute="echo App\Models\Therapy::where('name','Status Bar Demo Therapy')->value('id'), ' ', App\Models\GroupTherapy::where('name','Status Bar Demo Group')->value('id');"`

1. **Client, 1:1.** Sign in as `status_bar_client` and open "Status Bar Demo Therapy" (`/therapies/{id}`).
   - Without scrolling you see:
     - the name, then "Active" and "Created …";
     - "Open chat", "Propose a time" (only when no session is active; with the seeded live session it isn't there) and
       "⋯ More";
     - the status bar.
   - Open More with the keyboard (Tab to it, press Enter). "Make a report" opens the report form, and "Delete therapy"
     asks first; press Cancel.
   - Nothing scrolls sideways.
2. **Counsellor, 1:1.** Sign in as `status_bar_counsellor` on the same therapy. The buttons are "Open chat" and "Create
   session" (when sessions are left). More has "Create discussion" and "Make a report", plus "End therapy" when not in
   session. Below the status bar is the "Discussions" card.
3. **Group member.** Sign in as `status_bar_ama` and open "Status Bar Demo Group" (`/group-therapies/{id}`). You see
   "Open chat" and More, and More has "Make a report" and "Leave group". "Leave group" asks first, with the old
   explanation; press Cancel. Participants → Membership says to use More to leave.
4. **Sections.** Open "About this therapy" → "Details", then "Stats". Both stay open, and each chevron turns. Close one
   and its content goes. Tab reaches each heading button, and Enter or Space toggles it.
5. **Ended.** Sign in as `your_data_demo` and open "Your Data Demo Anonymous Therapy". It shows the "Ended" chip and the
   ended note. The buttons are "Open chat" and More, and More has only "Make a report".
6. **Paused.** Sign in as `paused_minor` and open "Paused Minor Demo Therapy". It shows the "Paused" chip, with the
   paused explanation straight under the header. There is no Propose or Edit. As `paused_minor_demo_counsellor`, the
   same therapy shows the counsellor's paused explanation and no "Create session".
7. **Seeded chat demo (busier data).** `maria_garcia` (client) and `sarah_johnson` (counsellor) on "Chat Demo Individual
   Therapy" and "Chat Demo Group Therapy". These have recent sessions, topics and, for Sarah, discussions.

## Test data

Every account's password is `password`.

| Use | Account | Record |
|---|---|---|
| 1:1 client (anonymous), live session | `status_bar_client` | "Status Bar Demo Therapy" |
| 1:1 counsellor, live session | `status_bar_counsellor` | "Status Bar Demo Therapy" |
| Group member | `status_bar_ama` (or `status_bar_kofi`) | "Status Bar Demo Group" |
| Group creator/counsellor | `status_bar_counsellor` | "Status Bar Demo Group" |
| Client with sessions, topics | `maria_garcia` | "Chat Demo Individual Therapy", "Chat Demo Group Therapy" |
| Counsellor with discussions | `sarah_johnson` | "Chat Demo Individual Therapy", "Chat Demo Group Therapy" |
| Ended therapy | `your_data_demo` | "Your Data Demo Anonymous Therapy" |
| Paused (guardian) therapy | `paused_minor`, `paused_minor_demo_counsellor` | "Paused Minor Demo Therapy" |

The live demo sessions last an hour after seeding. Top them up with
`docker compose exec -u www-data php php artisan db:seed --class=SessionStatusBarDemoSeeder` (and
`php artisan demo:refresh-chat` for the Chat Demo ones). See `documentation/seeded-data.md`.

## Tests

- `npm run test:js` runs `therapyActions.test.mjs` (every persona in the table above, plus paused, ended, in session,
  no sessions left, an administrator and an invitation link). It also runs `rawTextLint.test.mjs`, which enforces `ActionMenu`, `DisclosureSection`, `TherapyActions`,
  `TherapyRecentSections` and `TherapyDiscussions`. It also runs `i18n.test.mjs`, which checks that every
  `therapy.page.*` key exists.
- The Pest suite is unchanged and passes: no server behaviour, props or routes changed.
