# Video: real-provider checklist (SCRUM-317)

Everything about video that could only be checked against a live Daily or Chime account. This
environment has no sandbox keys, so the features below were built and tested with the fake provider
(`VIDEO_PROVIDER=fake`, SCRUM-458) and unit tests. SCRUM-317 is the single tracked place this gets
done: the full 1:1 and group matrix (join, leave, end, remove, raise hand / let speak, guardian
consent) on both providers, plus the items below.

How to run it: put sandbox keys in `.env.docker` (`VIDEO_PROVIDER=daily` or `chime` and that
provider's keys, see `.env.docker.example`), `docker compose up -d --force-recreate php queue
reverb`, and use two real browsers (two people, two machines or two profiles) with the seeded
accounts in `documentation/seeded-data.md` ("Video call", "Group video call"). To make a line weak,
use the browser's network throttling (devtools → Network → custom profile, e.g. 100 kbps / 30%
loss) or the OS's own (e.g. `tc netem` on Linux). Tick each item and note anything that differs in
`documentation/decision-log.md`.

Sources: decision-log entries SCRUM-458, SCRUM-459, SCRUM-460 (video on weak connections, SCRUM-28);
feature doc `documentation/features/scrum-28-video-weak-connections.md`. Session recording: decision-log entries
SCRUM-488 to SCRUM-494, `documentation/operations/session-recording-providers.md` and
`documentation/features/scrum-29-session-recording.md`.

## Daily

> **Hard rule (SCRUM-490):** one Daily domain and API key per environment. Never run these live tests against the
> production Daily account: the recording reconciler acts on every recording in its environment's rooms, and a test
> recording there would be treated as production's. Use a dedicated sandbox domain and key.

- [ ] **Session recording (SCRUM-490/SCRUM-29):** work through "Open items for SCRUM-317" in
  `documentation/operations/session-recording-providers.md` (REST start with/without the room's `enable_recording`,
  `null` clearing it, `instanceId` on stop and on list/get items, list order and paging, deleting an in-progress
  recording) before turning `RECORDING_DAILY_ROOM_ENABLE_FOR_START` on or `RECORDING_ENABLED` on in production.
  The items in "Daily: session recording" below are the recording checks from that list and the decision log (SCRUM-488 to SCRUM-494), one per line
  so each can be ticked. Feature doc: `documentation/features/scrum-29-session-recording.md`. Set
  `VIDEO_PROVIDER=daily`, `RECORDING_ENABLED=true` and `RECORDING_WEBHOOK_SECRET` on the sandbox, and use the
  "Recording Demo Therapy" accounts (`recording_demo_client`, `recording_demo_counsellor`) and its live session.

- [ ] **Token / room expiry is reported as expected** (SCRUM-459). Mint a short-lived room or token
  (or let one expire) during a call and log the `error` event's `errorMsg.type`. Expected: token
  expiry as `exp-token` (recoverable -- the app rejoins, the server mints a new token only while
  the session is in progress), room expiry as `exp-room` (terminal, "The video call ended."). If
  Daily reports either as `ejected`, the classification in `resources/js/Video/connectionPolicy.js` needs a
  change.
- [ ] **`network-connection` event values** (SCRUM-459). Throttle the network hard, then restore.
  Log every `network-connection` event: which `event` values arrive (`interrupted`, `connected`,
  ...), and that "Reconnecting…" shows while interrupted and clears when connected.
- [ ] **`networkState` → quality mapping** (SCRUM-459). With throttling, the header should go
  "Connection: good" → "weak" (Daily `warning`) → "very weak" (`bad`), and back.
- [ ] **Unsubscribing / resubscribing video works for everyone, including newcomers** (SCRUM-460).
  Person A presses "audio only": A receives no video from anyone (devtools network traffic drops),
  and someone who joins *after* that is also not received. "Turn video back on" brings every tile
  back, newcomers included.
- [ ] **`permissions.canSend` updates live after a revoke** (SCRUM-460). In a group call, let a
  member speak, wait until the app has paused their camera (throttle them), then revoke the floor.
  The member's `participants().local.permissions.canSend` must lose video/audio at once, and the
  app must not turn their camera back on when their line recovers.
- [ ] **Remote `tracks.video.state` reaches `off` promptly** (SCRUM-460). When A's camera pauses
  (throttle A), B's tile for A should change within a couple of seconds; "Video paused -- weak
  connection" only shows once Daily says A's video is off.
- [ ] **`app-message.fromId` matches the tile** (SCRUM-460). With three people, throttle A: only
  A's tile (on B's and C's screens) gets "Video paused -- weak connection", never another.
- [ ] **Provider reconnect keeps a speaking grant** (SCRUM-28 planning). A granted member's short
  drop (under the provider's own reconnect window) keeps the floor. Since SCRUM-497 an app-level rejoin keeps it too
  (below); a reload, "Leave" or their own "Join video" makes them raise a hand again.
- [ ] **A carried floor really comes back after connecting** (SCRUM-497, the user's decision D5). Give a member the
  floor, cut their network for longer than Daily's own reconnect window so the app rejoins. The new meeting token is
  receive-only (never `canSend`); once `joined-meeting` fires, the browser calls `sessions.video.speaking.resume` and the
  server's `update-permissions` must let them unmute without a counsellor granting again. Check it applies to a
  participant who connected a moment ago (no race with the connect), and that an anonymous member still can't turn the
  camera on.
- [ ] **The browser's resume fires on `joined-meeting`, once** (SCRUM-498). `DailyVideoClient.join()` resolves when
  `callObject.join()` does (i.e. on `joined-meeting`), and `useVideoSession.js` sends the resume right after. In devtools'
  network tab: exactly one `POST …/video/speaking/resume` per rejoin that carried a floor (two only if the first was a
  409), none for a first join, a reload or "Join video". After it, the panel says "You were reconnected and can still
  speak…", the mic button is muted and the camera off (even if they were unmuted before the drop), and unmuting really
  sends audio (`participants().local.permissions.canSend` includes audio). The "ends in Ns" warning matches the time left
  before the drop, not a fresh 5 minutes.
- [ ] **`update-permissions` for a key that isn't connected** (SCRUM-497). What does Daily answer when the participant
  key has no live participant (between a drop and the rejoin connecting, a resume sent too early, or after a mint
  failure)? An error, a silent no-op, or does it apply when they connect? The idle sweep, a guardian's "watch only" and
  a rejoin closing a floor it may not carry can all hit this; a failed mute leaves the grant open for the next sweep (or
  takes a minor out), a failed resume closes the carried floor.
- [ ] **A revoked or ejected member reuses an old token** (SCRUM-497 security review H2). Take a member's meeting token
  from devtools, then revoke their floor / set a minor to "watch only" / remove them, and join the room directly with
  that token outside the app (e.g. Daily's prebuilt page). Since D5 no member token is ever send-capable, so they must
  only be able to watch -- and after a removal, note whether the token still gets them in at all (tokens last until the
  session ends; shorter tokens are a follow-up).
- [ ] **`update-permissions` is keyed by our user id** (from the SCRUM-320 spike; left open in the
  SCRUM-328 closeout): the
  grant/revoke above actually reaches the right participant.

## Daily: session recording (SCRUM-29)

- [ ] **Baseline audit: nothing grants recording** (SCRUM-494, security L2). Before any recording test, join a call on
  a fresh session and check with `GET /rooms/:name` that the room has no `enable_recording` (absent, `null` or `false`),
  and decode the participant's meeting token (`GET /meeting-tokens/:token`, or the JWT payload) for both people: no
  `enable_recording` or `start_cloud_recording`, `is_owner` false and `permissions.canAdmin` false.
- [ ] **Who can start a recording** (open items 1, 2). With the room's `enable_recording: "cloud-audio-only"` and our
  usual token (`is_owner: false`, `canAdmin: false`), call `startRecording()` from the browser console: does it start?
  Then, with **no** `enable_recording` on the room or token, does our REST start (`POST /rooms/:name/recordings/start`,
  `type: cloud-audio-only`) work? If it does, `RECORDING_DAILY_ROOM_ENABLE_FOR_START` stays off for good.
- [ ] **The `enable_recording` room setting clears** (open items 3, 13). Update-room with `enable_recording: null`,
  then `GET /rooms/:name`: is `config.enable_recording` gone, `null` or `false` (all three, and `""`, count as cleared)?
  Does clearing it stop a running recording? Only if it clears may `RECORDING_DAILY_ROOM_ENABLE_FOR_START` ever go on.
- [ ] **Stop by `instanceId`** (open item 4). Does `POST /rooms/:name/recordings/stop` with `{"instanceId": ...}` stop
  the recording we started with that id, and only that one?
- [ ] **Webhook and recording events** (open items 5, 6, 14). Register the domain's webhook (`POST /webhooks`,
  `retryType: exponential`) and record a session: `recording.started`, `recording.ready-to-download` and
  `recording.error` arrive. Check that the HMAC-SHA256 over `X-Webhook-Timestamp + "." + rawBody` with the base64
  secret matches `X-Webhook-Signature`, and note the timestamp's unit (seconds or ms). What do
  `recording.started.started_by` and `room_name` hold for a REST start? (No webhook endpoint exists yet -- the
  reconciler polls -- so this informs the one to be built.) **Negative checks** (security L2), with a captured real delivery, against the verification rules in
  the SCRUM-489 decision-log entry (no endpoint exists yet, so check them with a script, and again on the endpoint once
  it is built): a body changed by one byte, a wrong `X-Webhook-Signature`, and a
  timestamp older than the allowed skew (we enforce about 5 minutes) or a replay of an event id already seen must all
  be rejected. Note the clock skew actually seen between Daily's timestamp and our servers. In the browser, do daily-js's `recording-started` /
  `recording-stopped` / `recording-error` reach **both** people, including someone who joins or rejoins while it is
  already running? The indicator also follows our server's status, so a miss there is only noted.
- [ ] **Audio-only recording type** (open item 7). The file is one `.m4a`, with no video track: note its container,
  codec and bitrate. Our stream (`/recordings/{id}/stream`, Range requests) plays it inline in Safari, Chrome and
  Firefox, including seeking.
- [ ] **Max duration.** Start a recording with a short `RECORDING_MAX_DURATION_SECONDS` (900, the lowest allowed) and
  let it run: Daily stops it at the cap, and the reconciler then takes it through `processing` to `available`.
- [ ] **Download-link host, for `RECORDING_DOWNLOAD_HOSTS`** (blocking, SCRUM-493 N2). Note the host of
  `GET /recordings/:id/access-link`'s link and of every redirect it makes. If it isn't under `daily.co`, add that exact
  bucket host to `RECORDING_DOWNLOAD_HOSTS` -- never all of `amazonaws.com` -- and confirm the copy-in then succeeds.
- [ ] **Download speed for a 90-minute file.** Record (or let run) a 90-minute session and time the copy-in's download:
  it must finish inside `CopyInSessionRecordingAction::DOWNLOAD_TIMEOUT_SECONDS` (540 s; the job's timeout is 600 s and
  the `recordings` connection's `retry_after` 900 s). Note the file size (expected about 50 MB; the cap is 300 MB).
- [ ] **The provider copy is actually deleted** (open item 8). After a copy-in (`provider_deleted_at` set), the access
  link stops working and `GET /recordings/:id` returns 404. Same after a withdrawal and after a participant's delete.
- [ ] **The reconciler's list and find calls** (open items 10, 11, 12). Do `GET /recordings` items, or
  `GET /recordings/:id`, carry the `instanceId` we sent, and the recording `type`? Is the list newest first, and does
  `starting_after=<id>` give the next (older) page? Does `DELETE /recordings/:id` refuse an `in-progress` recording?
  Then start a recording from the console in one of our rooms without our server (if item 1 allows it): the
  reconciler's next run stops and deletes it, logged as "A provider recording we do not hold was stopped or deleted".
- [ ] **Ask Daily support** (open item 9): the default retention of recordings in Daily's storage, and whether the
  Healthcare add-on's price and terms match the pricing page. Also (SCRUM-494, security L3): does `DELETE /recordings/:id` hard-delete the
  stored object at once, or is there a soft-delete window, versioning or a backup copy kept for some time -- and how
  long? The privacy policy says we "delete Daily's copy" (`legal.privacy.recordings.provider`); if Daily's deletion isn't
  immediate and final, that sentence must change (through SCRUM-364's review) before recording goes live. With that add-on, Daily-hosted recording is off and the
  privacy policy's "held for a short time by Daily" sentence would change (TT-3.4h / SCRUM-495).

## Chime

- [ ] **`audioVideoDidStart` after Chime's own reconnect** (SCRUM-459). Cut the network for ~10 s
  and restore it. Log whether `audioVideoDidStart` fires again after `connectionDidBecomePoor` /
  reconnect; "Reconnecting…" must clear either way.
- [ ] **`connectionDidSuggestStopVideo` → "very weak"** (SCRUM-459). Throttle hard: the header says
  "Connection: very weak" and the camera pauses.
- [ ] **Recoverable vs terminal session status codes** (SCRUM-459). A lost connection ends in a
  rejoin; a removal (`AudioAttendeeRemoved`, a counsellor's "remove") and the meeting ending
  (`MeetingEnded`) never rejoin. Note any status code seen that isn't on the allow-list in
  `resources/js/Video/connectionPolicy.js` (`CHIME_RECOVERABLE_STATUS_CODES`; unknown is terminal).
- [ ] **A stopped local tile reaches others as removed** (SCRUM-460). When A's camera pauses, B's
  tile for A changes (via `videoTileWasRemoved` or the tile's own state), not a frozen frame.
- [ ] **Paused remote tiles behave, including later arrivals** (SCRUM-460). A presses "audio only":
  existing remote tiles pause, and a tile for someone who joins later starts paused too. "Turn
  video back on" unpauses all of them.
- [ ] **Data messages arrive with the right sender id** (SCRUM-460). With three people, throttle A:
  only A's tile gets "Video paused -- weak connection" (topic `tt-net-pause`,
  `senderAttendeeId` matches A's tile).
- [ ] **Data messages are allowed for receive-only attendees** (SCRUM-460). A receive-only group
  member (attendee capabilities `None` for audio/video) still receives the others' `tt-net-pause`
  labels. (A watch-only member never sends one; that is expected.)
- [ ] **Presence-before-tile** (SCRUM-460). Join with a camera on and watch the others' screens:
  note whether a brief "Camera off" flashes before the tile arrives.
- [ ] **A carried floor really comes back after connecting** (SCRUM-497, D5). As for Daily above: the rejoin's
  attendee asks for Receive only; once the attendee has joined, the resume's `UpdateAttendeeCapabilities` lets them
  unmute without a new grant; an anonymous member stays audio only.
- [ ] **The browser's resume isn't sent before the attendee has joined** (SCRUM-498). `ChimeVideoClient.join()`
  resolves right after `audioVideo.start()`, not on `audioVideoDidStart` -- so the resume (sent as soon as `join()`
  resolves) may reach the server before Chime sees the attendee connected. Confirm `UpdateAttendeeCapabilities` applies
  to an attendee that hasn't connected yet (it exists from `CreateAttendee`); if it doesn't, make `join()` wait for
  `audioVideoDidStart` before resolving. Then as for Daily above: one resume per carried rejoin, the floor back muted with
  the camera off, the mic actually sends after unmuting, the idle countdown continues.
- [ ] **`CreateAttendee` is idempotent per ExternalUserId -- does it ignore the requested Capabilities?** (SCRUM-497.)
  A rejoin asks for a Receive-only attendee with the same ExternalUserId (the participant key); if Chime hands back the
  existing attendee unchanged, it keeps whatever it had. (a) A member with a carried floor would then publish before
  resuming -- harmless, they hold the floor. (b) A member whose floor the rejoin closed (e.g. a minor's consent went down
  to "watch only" without the live-call removal having run): since the SCRUM-497 review the rejoin mutes them at the
  provider (`UpdateAttendeeCapabilities`) and takes them out if that fails -- confirm the mute lands on the reused
  attendee.
- [ ] **A revoked or ejected member reuses old attendee credentials** (SCRUM-497 security review H2). As for Daily
  above: with a member's `JoinToken` from devtools, after a revoke / "watch only" / removal, join outside the app -- they
  must only be able to watch (or, after a removal, not get in: `DeleteAttendee` should invalidate the token).
- [ ] **Capacity counts people, not rows** (SCRUM-330). In a group call, have one person drop and
  rejoin several times; they must never be turned away as "maximum number of participants", and
  nobody else loses a place (the 25-person cap). The server side is covered by the SCRUM-330 cases
  in `tests/Unit/JoinVideoSessionActionTest.php`.
