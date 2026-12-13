# One picker for attaching cases, languages, religions, professions, topics and sessions (SCRUM-508)

## What was built

Everywhere one of these is attached to something, the app now uses the picker from the Preferences page
(SCRUM-393), `Components/PreferencePicker.vue`. It works the same way everywhere:

- Search comes first. The search box has a label.
- The matching items show as toggle chips that wrap onto new lines (no sideways scrolling). A chip has
  `aria-pressed` and shows a tick when it's chosen.
- "Load more ..." is a real button that loads the next page.
- "Can't find it? Add a ..." opens a small dialog (`Components/AddPreferenceItemModal.vue`) where you can add one
  that isn't listed. Only cases, languages, religions and professions can be added this way. The new item goes to
  the top of the list and is chosen.
- The chosen ones are listed underneath, with a count. Each has a "Remove ..." button.
- A max is shown as "N of max". When there's no max, the count reads "N chosen". With a max of one (the
  profession), choosing another replaces the chosen one.

The picker's rules (toggle, max, add, local search, what the add dialog posts) are in `Support/preferencePicker.js`
and tested in `tests/js/preferencePicker.test.mjs`. Its text is `ui.picker.*`, and both components are on the
raw-text lint's ENFORCED list.

| Where | What's attached | Lookup | Max | Can add |
|---|---|---|---|---|
| Preferences page (`/preferences`) | cases, languages, religions | `cases.get` / `languages.get` / `religions.get` | 20 each (`PreferenceRanking::MAX_PER_KIND`) | yes |
| Individual and group therapy form (create and edit) | the therapy's cases (`therapyForm.cases`, ids) | `cases.get` | none | yes (added as the signed-in user) |
| Counsellor profile, preferences dialog | the counsellor's cases, languages, religions | as above | none | yes (added as the Counsellor) |
| Counsellor profile, information dialog | the counsellor's profession | `professions.get` | 1 | yes (added as the Counsellor) |
| Session form (create and edit) | the session's cases | none: picks from the therapy's own cases | none | no |
| Session form (edit, 1:1 therapies only) | the session's topics | `api.topics.get` `{ therapyId }` | none | no |
| Topic form (create and edit) | the topic's sessions | `api.sessions.get` `{ therapyId }` | none | no |

Deleted, because nothing uses them any more:
- `Profile/Partials/ProfileCaseSection.vue`, `ProfileLanguageSection.vue`, `ProfileReligionSection.vue` and
  `ProfileProfessionSection.vue`.
- `CreateCaseModal.vue`, `CreateLanguageModal.vue`, `CreateReligionModal.vue` and `CreateProfessionModal.vue`.
- `PreferenceItem.vue`, `TopicSection.vue` and `SessionSection.vue`.

`TopicModal.vue` and `SessionModal.vue` only show what's attached, and they already did it with plain cards. They
just lost an unused `PreferenceItem` import.

**One backend change.** The counsellor preferences dialog now sends all three lists as they stand. On the server
(`UpdateCounsellorAction`), a list that's sent replaces the saved one, so an empty list clears that kind. Before
this, an empty list was ignored, so removing the last language did nothing. A list that isn't sent is still left
alone, which is what the information, contact, images and pricing dialogs rely on. This is tested in
`tests/Feature/CounsellorPreferencesUpdateTest.php`.

**What stays the same.**
- The therapy forms still send `cases` as ids. An edit starts with the therapy's saved cases chosen. The
  "locked after first session" rules don't touch cases.
- The session form's create path still sends the therapy's cases when you choose none.
- No endpoint changed apart from the counsellor-update rule above.
- A picker only loads when its dialog opens (`v-if="show"`). Before this, it loaded as soon as the page mounted the
  hidden dialog.
- A group session's form has no topic picker. Topics belong to 1:1 therapies (SCRUM-379). Before this, it showed a
  topic search that could never find anything.

## Test data

Every password is `password` (see `documentation/seeded-data.md`).

| What | Account | Record |
|---|---|---|
| Preferences | `maria_garcia` | `/preferences` |
| Create a therapy | `maria_garcia` | the "Create Therapy" button in the nav |
| Edit a therapy (saved cases already chosen) | `maria_garcia` | the therapy created in step 2. A therapy in session can't be edited, so the chat demo one won't do. |
| Counsellor preferences and information | `sarah_johnson` | her counsellor profile `/counsellor/1`. The seed gives her cases, languages, a religion and a profession. |
| Session form cases and topics | `sarah_johnson` | "Chat Demo Individual Therapy": 2 cases and 2 topics ("Chat Demo Topic: Sleep" and "Chat Demo Topic: Work stress") |
| Topic form sessions | `sarah_johnson` | the same therapy's chat page (`/therapies/{id}/chat`), "create topic" |

New seed data: the two cases and the two topics on "Chat Demo Individual Therapy" (`DatabaseSeeder`, chat demo
section).

## How to try it (390px and 1280px)

At 390px, check every dialog for sideways scrolling. There should be none. Only the dialog body scrolls, and the
chips wrap.

1. **Preferences** (`maria_garcia`, `/preferences`).
   - Type in the Cases search. The chips filter after a moment.
   - Tap a chip. It turns blue with a tick and appears under "Chosen cases" with "1 of 20".
   - Remove it with its × button. A screen reader reads that button as "Remove ...".
   - Click "Add a case" and add "Picker test case". The dialog closes, and the new case is at the top and chosen.
   - Click "set preferences" and reload. The choices are kept.
2. **Create a therapy** (`maria_garcia`, Create Therapy, then Individual, and again with Group).
   - The Cases section has the picker. Choose two cases and add a new one through "Add a case". The new one is
     chosen too.
   - Create the therapy, open it, and check that the cases are attached.
3. **Edit a therapy** (`maria_garcia`, the therapy from step 2, More, then Update).
   - Its cases are already chosen.
   - Remove one and update. The therapy now has one case.
   - Open Update again. Only that one is chosen.
4. **Counsellor preferences** (`sarah_johnson`, `/counsellor/1`, the edit button on the preferences card).
   - Her saved cases, languages and religion are already chosen. "update" is disabled until something changes.
   - Remove every language and update. Her profile now shows no languages. This is the backend fix.
   - Add a language through "Add a language", update, and it shows.
5. **Counsellor information** (`sarah_johnson`, the edit button on the top card).
   - Her profession is chosen, and the count shows "1 of 1".
   - Tap another profession. It replaces hers. Update, and the profile shows the new one.
   - "Add a profession" adds one and chooses it.
6. **Session form** (`sarah_johnson`, "Chat Demo Individual Therapy", "create session").
   - The Cases section lists only the therapy's two cases, with no search box (the list is short).
   - Choose one and create the session.
   - Edit that session ("show actions", then update). The chosen case is kept. The Topics section searches the
     therapy's topics: choose "Chat Demo Topic: Sleep" and update.
7. **Topic form** (`sarah_johnson`, the chat page, "create topic").
   - The Sessions section lists the therapy's sessions. Choose one and create the topic.
   - Edit the topic. The session is already chosen.
8. **Group session** (`sarah_johnson`, "Chat Demo Group Therapy", edit "Chat Demo Group Live Session"). There is no
   Topics section.
