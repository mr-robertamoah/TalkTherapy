# My sessions, account menu shortcuts and the guardian hub (SCRUM-524, UI-15, epic SCRUM-508)

Three things for people who aren't counsellors, plus a jump menu on the profile page:

- **`/my-sessions`, "My sessions".** A client's upcoming sessions across every therapy and group they take part in, on
  one page, grouped by day. Each row opens its therapy (or group) page, or joins its chat once an online session is due.
- **Account menu shortcuts.** My sessions, My wards (guardians only), Journal and Your data, in the desktop account
  dropdown and in the phone menu.
- **`/guardian/wards`, "My wards".** The guardian hub: requests waiting for the guardian's answer, their wards'
  therapies and groups, and their guardianships (with each ward's payments link).
- **Profile "Jump to" menu.** One link per card on `/profile`.

## What was built

| Piece | Where | What it does |
| --- | --- | --- |
| Routes | `routes/web.php` | `sessions.mine` (`GET /my-sessions`) and `guardian.wards` (`GET /guardian/wards`). Sign-in needed, 60 a minute, GET only, no user id in either. |
| `GetClientUpcomingSessionsAction` | `app/Actions/Session/` | Sessions not finished (not held/abandoned/failed) whose end is still ahead (a running one counts), in therapies the person is the **client** of (a help chat excluded) and groups they created or are a **current** member of. Ended therapies are left out. Not a therapy they counsel, not a ward's. The first 50, earliest first, and the total. |
| `ClientSessionResource` | `app/Http/Resources/` | One row: id, name, type, status, start/end, `forType`, `for: {id, name}`. Nothing about any person, so no anonymity rule is involved. |
| `MySessionsController`, `Sessions/Mine.vue` | | The page. `Support/mySessions.js` groups rows by local day ("Today", "Tomorrow", then the date) and picks Join or Open with the counsellor dashboard's own rule (`Support/todaySessions.js`). Tests: `tests/js/mySessions.test.mjs`. |
| `RequestService::guardianApprovals()` | `app/Services/` | The same pending, addressed-to-you requests as the Requests badge (`visibleTo`), narrowed to the guardian types: a ward's date-of-birth change and someone asking you to be their guardian. The first 10, newest first, and the total. |
| `GuardianHubController`, `Guardian/Wards.vue` | | The hub. Adults only (only adults can be guardians, SCRUM-441): a minor is sent home with an alert. An adult who is no one's guardian gets the page with nothing in it. Requests are answered in place (`RequestBadge`, as on the counsellor dashboard). |
| `WardTherapiesSection.vue` | `resources/js/Components/` | The wards' therapies and groups, from the existing `api.therapies.ward` / `api.group.therapies.ward` endpoints (the Therapies page's ward section), with each group's video consent button. Nothing new is fetched. |
| `GuardianshipSection.vue` | (existing) | Shown on the hub as on the profile: wards, their payments link (SCRUM-534), remove. |
| Layout | `AuthenticatedLayout.vue` | "My sessions" in the top bar for anyone without a counsellor profile; the four shortcuts in the account menu (desktop and phone). |
| Profile | `Profile/Show.vue` | A "Jump to" menu, each card an anchor (`#profile-section-<key>`); a "Open My wards" link on the guardianship card for guardians. |
| Strings | `lang/en/my_sessions.php`, `lang/en/guardian.php`, `layout.nav.*`, `profile.page.sections.*` | |
| Seeder | `database/seeders/MySessionsAndGuardianHubDemoSeeder.php` | Called from `DatabaseSeeder`. |

## Privacy

- My sessions lists only the signed-in person's own sessions as a client and shows no people at all.
- The hub shows nothing a guardian couldn't already see: approvals come from the Requests list's own query, ward
  therapies from the existing ward endpoints, guardianships from the existing card. No guardian query or policy was
  changed.

## Test data

Every account's password is `password` (see `documentation/seeded-data.md`, "My sessions and the guardian hub").
On an existing local database: `docker compose exec -u www-data php php artisan db:seed --class=MySessionsAndGuardianHubDemoSeeder`.
Session times are relative to when it was seeded.

| Account | Use it to |
| --- | --- |
| `my_sessions_demo_client` | See My sessions: "later today", tomorrow, in 3 days (anonymous therapy, in person), in a week (group) and in two weeks. The held session from yesterday is not listed. |
| `guardian_hub_demo_guardian` | See the hub: two requests waiting (the ward's date-of-birth change, `guardian_hub_demo_asking_minor` asking to be their ward), the ward's therapy and group, the guardianship card. |
| `guardian_hub_demo_ward` (15) | The ward. Signed in, `/guardian/wards` sends them home (a minor). |

## Try it

1. Sign in as `my_sessions_demo_client`. "My sessions" is in the top bar (and the account menu). The page lists five
   sessions under Today / Tomorrow / dates. "Open" goes to the therapy or group page. A session due within 5 minutes,
   or running, shows "Join" (to its chat).
2. Open the account menu (desktop) or the phone menu: Journal and Your data open `/profile/journal` and
   `/profile/your-data`. "My wards" is not there (no wards).
3. On `/profile`, use "Jump to": each link scrolls to its card.
4. Sign in as `guardian_hub_demo_guardian`. Account menu, "My wards". "Waiting for your answer" shows the two requests;
   accept or reject one and the list reloads. "Your wards' therapies" shows "Guardian Hub Demo Ward Therapy" and
   "Guardian Hub Demo Ward Group" (with "Video consent"). The guardianship card lists the ward with "Payments".
5. Sign in as `guardian_hub_demo_ward` and visit `/guardian/wards`: sent home with "Only adults can be guardians."
