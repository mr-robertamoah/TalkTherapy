# Every "are you sure" on the shared ConfirmDialog (SCRUM-538, UI-4b)

Follow-up to SCRUM-513, which built `Components/ConfirmDialog.vue` + `Composables/useConfirm.js` (see
`ui-modal-and-buttons.md`). This moves every remaining hand-made confirmation onto it: the old "Are you sure you want
to ..." MiniModals, inline "confirm delete / cancel" second clicks, inline red confirm panels, and two actions that
asked nothing at all (abandoning a discussion, deleting a message "for me").

Every converted dialog:

- has a specific title ("Delete this post?") and one sentence saying what is lost;
- has Cancel (secondary) beside Confirm (danger -- primary only where nothing is lost: the two "invite to a regular
  therapy" dialogs);
- closes on Escape, the backdrop or Cancel (not while the request runs), and focus goes back to the button that opened
  it (or, when that button went with the deleted row, to the dialog still open beneath / the page heading);
- when the action fails, stays open, busy no longer, and shows why (the server's refusal, else a generic line).

A Node test (`tests/js/confirmDialogs.test.mjs`) now fails on any "are you sure" / "are sure" wording, a browser
`confirm()`, or an inline `confirm delete|remove|end|withdraw|revoke|skip` button in `resources/js` or `lang/en`.

Also fixed on the way: `inertiaAsPromise(router, url, { method: 'delete' })` passed its options as the visit's *data*
(the router's `delete`/`get` take `(url, options)`), so its callbacks never ran and the dialog stayed busy.
`Support/confirm.js` `routerVisitArgs()` builds the right arguments (tested).

## Test data

Every account's password is `password`, except the super admin `mr_robertamoah` (see `documentation/seeded-data.md`).
No new seed data was needed: each action below runs on records the seed already makes (or that you make in a click
first, e.g. a comment or a join link). To see a failure kept in the dialog, stop the network in devtools (offline)
before pressing confirm, or use the refusals named below.

## How to try each one

| # | Action | Where (file) | Account | How to reach it |
|---|---|---|---|---|
| 1 | Delete a therapy (error now in the dialog) | `Pages/UnifiedTherapy.vue` | `maria_garcia` | Her "Chat Demo Individual Therapy" page → **More** → Delete. Also End therapy and, on a group, Leave (`leave_demo_anonymous_member` on "Leave Demo Group Therapy" → More → Leave). |
| 2 | Delete a therapy/group link | `Components/LinkComponent.vue` | `leave_demo_creator` | "Leave Demo Group Therapy" → Participants → member/counsellor links → **delete** (now a real button). |
| 3 | Delete a comment | `Components/CommentBadge.vue` | any user, e.g. `maria_garcia` | Home → any post → comments → add one → **Delete** under it. |
| 4 | Delete a post | `Components/PostComponent.vue` | `lisa_anderson` | Home → her "[Recognition demo: post] ..." post → **delete**. |
| 5 | Delete a how-to | `Components/AdminHowToComponent.vue` | `mr_robertamoah` | `/administrator/how-tos` → a how-to → show actions → **delete**. |
| 6 | Delete a user account | `Components/AdminUsersComponent.vue` | `mr_robertamoah` | `/administrator/users` → a row's **Delete** (e.g. `no_dob_demo_user`). |
| 7 | Delete a counsellor profile | `Pages/Admin/People/Counsellors.vue` | `mr_robertamoah` | `/administrator/counsellors` → **Delete** on Dr. Blocked Counsellor: refused (in-session therapy) and the reason stays in the dialog; Dr. Deletable Counsellor succeeds. |
| 8 | Delete a message for me | `Components/MessageBadge.vue` | `maria_garcia` | "Chat Demo Individual Therapy" chat page → a message from Dr. Sarah Johnson → its actions → **delete for me**. |
| 9 | Abandon a discussion | `Components/DiscussionModal.vue` | `sarah_johnson` | "Chat Demo Discussion" (or "Editable Demo Discussion") → open it → Actions → **abandon discussion**. |
| 10 | End / delete a commission-free period | `Pages/Admin/Payouts.vue` | `mr_robertamoah` | `/administrator/payouts` → Commission-free periods → **delete** on "Demo: Mental Health Awareness week (upcoming)". (End now appears on an active period.) |
| 11 | End / delete a counsellor's fee waiver | `Pages/Admin/Recognition.vue`, `Components/Admin/AdminRecognitionRow.vue` | `mr_robertamoah` | `/administrator/recognition` (last month) → `sarah_johnson`'s row → Fee waiver → **delete**. |
| 12 | Delete my account | `Pages/Profile/Partials/DeleteUserForm.vue` | `no_dob_demo_user` | Profile → Delete Account. The password field is in the dialog; a wrong one shows under the field. |
| 13 | Delete my counsellor account | `Pages/Profile/Counsellor/Show.vue` | `deletable_counsellor` (succeeds), `blocked_counsellor` (refused, reason shown in the dialog) | Own counsellor profile → **delete account**. |
| 14 | Delete a journal entry / the whole journal | `Pages/Profile/Journal.vue` | `journal_days_demo` | Profile → Journal → a day → **Delete**, or **Delete my whole journal**. |
| 15 | Remove a ward | `Components/GuardianshipSection.vue` | `leave_demo_guardian` | Profile → Guardianship → **Remove** beside Milo Minor. |
| 16 | Delete my testimonial | `Components/TestimonialSection.vue` | `suspension_demo_client` | Profile → Testimonial → **delete**. |
| 17 | Clear my pricing | `Components/UpdateCounsellorPricing.vue` | `sarah_johnson` | Own counsellor profile → pricing edit → **clear pricing**. |
| 18 | Revoke video consent (1:1, minor) | `Components/VideoConsentPanel.vue` | `video_consent_demo_guardian` | The minor's therapy → Video consent → approve, then **revoke consent**. |
| 19 | Withdraw group video consent | `Components/GroupVideoConsentModal.vue` | `group_video_call_demo_guardian` | `/therapies` → Ward section → Group therapies → **video consent** → approve, then **withdraw**. |
| 20 | Stop recording / delete a session's recording (live call) | `Components/VideoRecordingControls.vue` | `recording_demo_client` / `recording_demo_counsellor` | Recording on (see seeded-data "Session recording"); "Recording Demo Live Session" call → **Stop recording for this session**. |
| 21 | Delete a session's recording (list) | `Components/SessionRecordingsList.vue` | `recording_demo_client` | "Recording Demo Therapy" → Session recordings → **Delete** (or Profile → Your data → recordings). |
| 22 | Close an in-person session as a no-show | `Components/SessionAttendanceModal.vue` | `michael_chen` | "In-Person Demo Therapy" → "In-Person Attendance Demo Session" → attendance → mark absent, save → **close as a no-show**. |
| 23 | Revoke an organization join link | `Pages/Organization/Partials/SelfApplyLinkPanel.vue` | `org_demo_admin` | `/organizations/1` → Join links → create one → **revoke**. |
| 24 | Withdraw my org application | `Pages/Organization/Partials/MyPendingApplicationsSection.vue` | `org_demo_member_applicant` | My organizations → Pending applications → **withdraw**. |
| 25 | End a help chat / invite to a regular therapy | `Pages/Help/Chat.vue` | `help_demo_user` + `help_demo_counsellor` (two browsers) | The person taps **I need help now**, the counsellor accepts; either → **End chat**. On an ended chat the counsellor → **Invite to a regular therapy** (primary). |
| 26 | Remove an emergency number | `Pages/Admin/EmergencyNumbers.vue` | `mr_robertamoah` | `/administrator/emergency-numbers` → **Remove** on the "TEST ONLY" number. |
| 27 | Delete a therapy (admin) | `Pages/Admin/Therapies.vue` | `mr_robertamoah` | `/administrator/therapies` → **Delete** on a row (recordings choice still in the dialog). |
| 28 | Close / invite a help request (admin) | `Pages/Admin/HelpRequests.vue` | `mr_robertamoah` | `/administrator/help-requests` → an open request → **Close** (optional note in the dialog) or **Invite to a regular therapy**. |

For each: Escape and a backdrop click cancel; the focus ring lands back on the button pressed; with the network off,
Confirm shows an error inside the dialog and the dialog stays open.

## Not converted

The recognition page's **approve / skip / add** step (`AdminRecognitionRow.vue`, `Recognition.vue`) stays inline: the
approve step is a small form (the optional fee waiver) more than a confirmation, and skip/add share that row panel.
See the SCRUM-538 decision-log entry.
