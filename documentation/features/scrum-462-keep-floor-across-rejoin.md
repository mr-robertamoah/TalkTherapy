# Keep the speaking floor across a rejoin (SCRUM-462, TT-3.3-follow-up-1)

In a group video call, ordinary members join receive-only (watching). A counsellor can let one speak (the "floor").
Before this feature, a member whose connection dropped long enough for the app to rejoin by itself lost the floor and
had to raise their hand again. Now an **automatic** rejoin keeps it: the member comes back muted with the camera off,
can unmute without asking again, and the floor's idle countdown carries on from where it was.

Delivered in three PRs:

| Slice | Ticket | What |
|---|---|---|
| 1a | SCRUM-496 | A counsellor's grant/revoke and the idle sweep run under the person's join lock (`VideoJoinLock`), so none of them interleaves with a join or rejoin. A busy lock is a 409 for grant/revoke ("This person is joining the video call right now…") and a skipped-until-next-run for the sweep. |
| 1b | SCRUM-497 | Backend carry: on an automatic rejoin (`rejoin: true` + `videoSessionId`), `CarryForwardSpeakingGrantAction` moves the open grant from the dropped join to the new one (`carried_from_grant_id`, the old one closed as `REJOINED`), re-checking eligibility. The rejoin's token is **always receive-only** (decision D5); the join payload says `speakingGrantCarried: true`, `speakingGrantIdleRemaining`, and `canRaiseHand: false`. `POST /sessions/{id}/video/speaking/resume` gives the floor back at the provider. Leave closes the floor (`LEFT`). |
| 1c | SCRUM-498 | Frontend: once the rejoined call is connected, the browser calls resume, then shows the floor muted with the camera off and the server's idle countdown. |

## The rules

- **Automatic rejoins only.** Only the app's own rejoin after a dropped connection carries the floor. The person's own
  "join video", a page reload, a second tab and "Leave" all start (or end) without it.
- **Minors are re-checked.** An under-18 keeps the floor only if their guardian's consent still allows speaking (and
  they aren't anonymous in the group). A consent that went down to "watch only" while they were away means no floor;
  the call is told it as a plain revoke, never that they are a minor.
- **Receive-only token + resume (D5).** No member's token can ever send, so a copied token is useless after a revoke,
  "watch only" or removal. The floor is opened at the provider by the resume call, which re-checks everything again
  (membership, receive-only, the minor rule, the granter still being one of the group's counsellors, and the idle
  clock).
- **Leave / reload drop the floor.** "Leave" closes it (reason `LEFT`, muted at the provider, the call told). A reload or
  a manual "join video" opens a new join that carries nothing; the dropped join's grant is left for the idle sweep.
  The browser's own clean-up after an automatic rejoin attempt that failed to connect is **not** a Leave when that
  attempt carried a floor (SCRUM-498): the next attempt carries it again, and if the rejoin gives up, the idle sweep
  ends the floor, muting at the provider.
- **A revoke while away sticks.** A counsellor who presses "stop" while the member is reconnecting revokes the floor on
  the dropped join, so there is nothing left to carry. A revoke that lands while the resume is in flight wins too: the
  browser ignores a "you can speak" answer that arrives after its own revoke broadcast.
- **The idle clock is preserved.** The carried grant keeps the original `last_activity_at`; the resume answers with the
  seconds left, and the browser's "Your permission to speak ends in Ns unless you unmute" countdown starts from there,
  not from a fresh 5 minutes.
- **Always muted on return.** Even if the member was unmuted before the drop, the floor comes back muted with the
  camera off (this overrides SCRUM-460's "a rejoin keeps your own mute"): nothing goes live until they choose.
- **A refusal says nothing.** If the server won't give the floor back (re-check failed, nothing carried, already idle),
  the answer is the same neutral `200 {canSendAudio: false}` as for someone who had nothing, and the browser ends exactly
  like a join that carried nothing: watching, "raise hand" offered. Only a provider failure (502) is told: "We couldn't
  give you back your permission to speak just now. Raise your hand to ask again." A 409 (their own join lock busy) is
  retried once after 1.5 s, then treated as a refusal.

Where the browser logic lives: `resources/js/Composables/useVideoSession.js` (`resumeCarriedFloor()`,
`applyResumedFloor()`, `endCarriedFloor()`), with every decision in `resources/js/Video/speakingResumePolicy.js`
(node tests in `tests/js/speakingResumePolicy.test.mjs`). The text is in `lang/en/video.php` under `video.speaking.*`.

## Test data

Use the existing seeded group (no new seed data is needed): **"Group Video Call Demo"**, which always has an
immediately in-progress, online session (seeded by `database/seeders/DatabaseSeeder.php`; listed in
`documentation/seeded-data.md` under "Group video call + participant removal + speaking permission").

| Account | Password | Role here |
|---|---|---|
| `group_video_call_demo_counsellor` | `password` | The group's counsellor -- grants and revokes the floor. |
| `group_video_call_demo_member` | `password` | An ordinary adult member -- joins receive-only, raises a hand, is given the floor, then drops. |
| `group_video_call_demo_anonymous_member` | `password` | Optional: an anonymous member -- the floor comes back audio only (no camera button). |
| `group_video_call_demo_minor_member` | `password` | Optional: a minor -- needs `group_video_call_demo_guardian` to approve "also speak" first; set it back to "watch only" while they're dropped to see the floor not come back. |

## How to try it (fake provider, two browsers)

Setup (local only -- the fake is refused anywhere else):

1. In `.env.docker` set `VIDEO_PROVIDER=fake`, then `docker compose up -d --force-recreate php queue`.
2. Optionally shorten the idle timeout to see the countdown sooner: `VIDEO_SPEAKING_GRANT_IDLE_TIMEOUT=90` (minimum
   30), then recreate php and queue again. The queue container runs the scheduler, which runs the idle sweep every
   minute.
3. `window.__ttFakeVideo` only exists in a **development** build: a production `vite build` drops it. Use the Vite
   dev server (`http://localhost:8000` with the `vite` container running), or, to QA from a build, build it as
   `NODE_ENV=development vite build --mode development`.

Two browser contexts (e.g. a normal and a private window):

1. **Counsellor:** log in as `group_video_call_demo_counsellor`, open "Group Video Call Demo" → its chat page
   (`/group-therapies/{id}/chat`) → **join video**.
2. **Member:** log in as `group_video_call_demo_member`, same page → **join video**. The panel says "You are watching".
   Click **raise hand**.
3. **Counsellor:** under "Raised hands", click **let speak** for the member.
4. **Member:** the panel turns green, "You can speak now". Click unmute (accept the one-time "Before you start
   speaking" warning) -- in the console `__ttFakeVideo.state().audioOn` is `true`.
5. **Member: force an app-level rejoin.** In the member's devtools console run:

   ```js
   __ttFakeVideo.dropRecoverable()
   ```

   The panel shows "Reconnecting…", and after about 2 s the app rejoins by itself (a `POST …/video/join` with
   `{"rejoin": true, "videoSessionId": …}` in the network tab; its response has `participant.speakingGrantCarried:
   true`). Then exactly one `POST …/video/speaking/resume`, answered `{"canSendAudio": true, "canSendVideo": true,
   "speakingGrantIdleRemaining": …}`.

   (Going offline in the browser alone doesn't drop the fake -- there's no provider connection to lose; use
   `dropRecoverable()`.)

   **Hold the member "away" for as long as you need** (for the revoke / minor cases below): take the member's context
   offline first -- Playwright `context.setOffline(true)`, or devtools → Network → "Offline" -- then run
   `__ttFakeVideo.dropRecoverable()`. The automatic rejoin waits for the browser to be online again (up to the 60 s
   reconnect window) without sending anything; do whatever needs doing in the other browser, then go back online
   (`context.setOffline(false)`) and the rejoin goes ahead.

   **A failed rejoin attempt keeps the floor too:** run `__ttFakeVideo.failNextJoin('Error')` *before*
   `dropRecoverable()`. The first rejoin's join call succeeds (and carries the floor) but the "provider" then fails;
   the app does **not** send a Leave for it (that would give the floor up), and the second attempt ~5 s later carries
   it again and resumes. Don't pass more than 1: a provider failure is retried only once, then the call lands on "We
   couldn't reconnect", and its "try again" is the person's own join, which carries nothing.

### What success looks like

- **Member:** the green "You can speak now" panel is back, with "You were reconnected and can still speak." (next to
  the usual "You are muted. Unmute when you're ready."). The mic button is **muted** and the camera **off**, even
  though they were unmuted before the drop (`__ttFakeVideo.state()` → `audioOn: false, videoOn: false`). Before
  unmuting, wait for `__ttFakeVideo.state().canSend.audio` to be `true` -- the fake only opens it when the resume's
  grant broadcast arrives over Reverb, which can land a moment after the answer; unmuting before that is refused as a
  media error. Then unmuting works -- no new "let speak" -- and the notice goes away.
- **Member, idle countdown:** stay muted. With the default 300 s timeout the "Your permission to speak ends in Ns unless
  you unmute" warning appears in the last 60 s *of the original grant's clock* (counting the time before the drop), not
  5 minutes after the rejoin. When it reaches 0 the sweep ends the floor ("…because you stayed muted for a while. Raise
  your hand to ask again.").
- **Counsellor:** the member stays (or, on a real provider, after a moment of their tile having left, is listed again)
  under "Speaking" with a **stop** button once the resume has run -- the resume broadcasts the grant to the call.
- **Nothing carried:** reload the member's page and **join video** again -- they are back to "You are watching" with
  **raise hand**, no notice, no resume call (the payload's `speakingGrantCarried` is `false`).

### Other cases worth checking

- **Revoke while away:** after step 4, take the member offline and `dropRecoverable()` (as above); the counsellor
  clicks **stop** for them; bring the member back online. The rejoin's payload has `speakingGrantCarried: false`, no
  resume is sent -- "You are watching", raise hand offered, no notice.
- **Leave drops it:** member clicks "leave call", then **join video** -- watching, raise hand offered.
- **Anonymous member:** repeat with `group_video_call_demo_anonymous_member` -- the floor comes back with audio only
  (the "Audio only: your camera stays off…" note, `canSendVideo: false`).
- **Minor re-checked:** give `group_video_call_demo_minor_member` the floor (after the guardian chose "also speak"),
  take them offline + `dropRecoverable()`, and meanwhile have `group_video_call_demo_guardian` set the group's consent
  to "watch only". Back online, the rejoin comes back watching, and no "raise hand" is offered (the speaking note
  explains it).

## Known limits

- **Two fake browsers don't see each other's video** -- only the hand/speaking broadcasts (Reverb) connect them, which
  is all this feature needs.
- **A 502 can't be forced on the fake** (its provider never fails `updateParticipantCapabilities`); the 502 and 409
  paths are covered by the policy's node tests and the backend's Pest tests (`CarryForwardSpeakingGrantTest`).
- **The composable itself has no JS test harness** (as for SCRUM-459/460): its wiring is checked in the browser; the
  decisions it makes have node tests.
- **Real providers are unverified** until SCRUM-317: whether Daily's `update-permissions` / Chime's
  `UpdateAttendeeCapabilities` apply to a participant who connected a moment ago, and Chime's `join()` resolving before
  `audioVideoDidStart` -- see `documentation/operations/video-real-provider-checklist.md`.
- Counsellors' "Speaking" list still shows a carried floor that hasn't been resumed yet (a moment between the rejoin and
  the resume) -- accepted in SCRUM-497.
- **The server's 502 message isn't shown.** `ResumeCarriedSpeakingGrantAction::COULD_NOT_RESUME` is what the endpoint
  says; the browser shows its own translated line (`video.speaking.floor_not_resumed`) instead. The two are worded
  slightly differently and must say the same thing (a comment on the constant says so).
- **A carried floor left behind when the rejoin gives up** (every attempt failed after one of them carried it, so the
  browser sent no Leave): the grant stays open on that attempt's row until the idle sweep closes it -- at most the idle
  timeout plus up to 60 s (the sweep runs every minute), muting at the provider. Until then counsellors still list the
  member under "Speaking". Deliberately no "give-up Leave" (SCRUM-498 security review Low-2): the token was
  receive-only, and the sweep already bounds it.
- The rest of the call panel's text is still English-only (not yet moved to `lang/`); only this feature's two new
  notices are translated.
