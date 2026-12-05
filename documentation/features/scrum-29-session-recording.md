# Session recording (SCRUM-29, TT-3.4)

A counsellor in a 1:1 video session can ask to record it. The recording is sound only, and it only starts once both
people have agreed in the call. Either person can turn recording off, and it then stays off for the rest of that
session. The recording is copied off the video provider into our own private storage and kept for a set number of
days. Both people can play it back or delete it. The TalkTherapy team can only listen to it while looking into a
complaint, and each play is logged.

**Recording is switched off** (`RECORDING_ENABLED` unset). It stays off until SCRUM-364's legal review covers the
recording wording, and in production until TT-3.4h (SCRUM-495) puts private object storage in place.

The judgment calls behind everything below are in `documentation/decision-log.md`, in the "SCRUM-29 (TT-3.4)" section
and its SCRUM-488 to SCRUM-494 entries. The provider research and the list of live checks still to do are in
`documentation/operations/session-recording-providers.md`.

## What was built (slices a-f)

| Slice | Ticket | What |
|---|---|---|
| a | SCRUM-488 | Desk research on Daily and Chime recording: who can start one, REST start and stop, webhooks, the recordings API, custom buckets and prices. No code. |
| b | SCRUM-489 | Data model: `session_recordings`, with one active recording per call enforced in the database, and `session_recording_consents`, which is append-only and enforced by triggers. Also the eligibility gate (`EnsureRecordingIsAllowedForSessionAction`), the `video.recording` settings, the private `session_recordings` disk and the feature toggle (`SessionRecordingFeature`). |
| c | SCRUM-490 | `RecordingProviderInterface` with Daily, fake and "unsupported" (Chime) implementations, plus start and stop jobs, the shared delete path (`DeleteSessionRecordingAction`) and the reconciler (`recordings:reconcile`, every 5 minutes). The reconciler settles stuck recordings, deletes provider copies, and stops and deletes any recording in our rooms that we didn't start. |
| d | SCRUM-491 | Consent and withdrawal endpoints: ask, agree, withdraw. Requests expire. Ending the call stops the recording, and a withdrawal deletes it. Plus the complaint hold (`RecordingComplaintHold`), what happens to recordings when a therapy is deleted, and the administrator's "delete recordings now" option. |
| e | SCRUM-492 | Call panel UI: the "Recording" indicator, "Ask to record", the versioned consent dialog, and "Stop recording for this session". Live updates come over `sessions.{id}` (status and version only) plus a state endpoint. |
| f | SCRUM-493 | After the call: copy-in to our disk (its own `recordings` queue and worker), playback through signed, re-authorised streaming, the hourly retention sweep (`recordings:sweep`), a participant's delete, account erasure, and the recordings lists (therapy page card, "What we hold about you", the admin report page, the suspended page). |
| g | SCRUM-494 | This closeout: the privacy policy section, this document, seeded data, and the real-provider checklist items. |
| h | SCRUM-495 | Production storage and a live provider test. **Blocked** on the deployment decision, SCRUM-317 and SCRUM-364. |

### Who and what can be recorded

Only an online session of a 1:1 therapy between a client and a different counsellor, both adults. The client counts
as a minor if the therapy's `client_was_minor_at_creation` snapshot says so, or if their date of birth says so today.
A person with no date of birth counts as a minor, so the check fails closed. Group sessions, anonymous therapies and
urgent help chats are never recorded. Only the session's counsellor can ask, and they must be in the call, at most
`RECORDING_MAX_ASKS_PER_SESSION` times per session. Asking is not agreeing: the counsellor presses "Agree" too.
There's no decline endpoint. "Don't record" only closes the prompt, so declining can't be told apart from not
answering, and the request ends as `not_recorded` when its window runs out.

## The feature toggle

`App\Support\SessionRecordingFeature::isOn()` is the only answer to "is recording on?". Code never reads
`video.recording.enabled` directly, and an architecture test enforces that. It is on only when **all** of these hold:

1. `RECORDING_ENABLED=true`.
2. `VIDEO_PROVIDER` is one of `video.recording.supported_providers` (`daily`, `fake`). Chime is not supported yet.
3. If the provider is `fake`, the environment is `local` or `testing`.
4. Outside `local`/`testing` (staging included):
   - the `session_recordings` disk is private S3: driver `s3`, visibility not `public`, no `url`, and `throw => true`;
   - on Daily, `RECORDING_WEBHOOK_SECRET` is set.

If the flag is on but something else is missing, the log gets one warning per process naming what's missing (names
only). `SessionRecordingFeature::missingPrerequisites()` lists them.

**What the toggle gates:** asking and agreeing, the start and copy-in jobs, and participants' playback (including the
therapy page's card). **What it never gates:** withdrawing, deleting, the retention sweep, account erasure, the
reconciler's deletions, "What we hold about you", and an administrator's complaint-review playback.

## Environment variables

All are optional, and the defaults are safe. Each `RECORDING_*` value below is range-checked in `config/video.php`.
An out-of-range, blank or non-numeric value falls back to the default, so a typo never means "delete tomorrow".

| Variable | Default | What it does |
|---|---|---|
| `RECORDING_ENABLED` | `false` | The flag (prerequisite 1 above). |
| `VIDEO_PROVIDER` | `daily` | Which provider is used: `daily`, `chime` or `fake` (local only). Recording needs `daily` or `fake`. |
| `RECORDING_RETENTION_DAYS` | `30` (1-365) | How long a recording is kept, counted from when it was made (`created_at`). Shown in the consent dialog, the privacy policy and Your Data. |
| `RECORDING_VIEWERS` | `client,counsellor` | Who may play a recording. Unknown values are dropped, and an empty list means nobody. Administrators are never on this list. |
| `RECORDING_ADMIN_VIA_COMPLAINT_REVIEW` | `true` | Whether an administrator reviewing a complaint may play the recording. Every play is logged. |
| `RECORDING_WEBHOOK_SECRET` | empty | Daily's webhook HMAC secret. Required on Daily outside local/testing (prerequisite 4). |
| `RECORDING_MAX_DURATION_SECONDS` | `5400` (900-10800) | `maxDuration` sent with every Daily start. |
| `RECORDING_CONSENT_WINDOW_SECONDS` | `120` (30-600) | How long a request waits for both people to agree. |
| `RECORDING_MAX_ASKS_PER_SESSION` | `3` (1-10) | Requests allowed per session. After a request runs out unanswered, the counsellor must also wait one window before asking again. |
| `RECORDING_DELETED_THERAPY_RETENTION_DAYS` | `7` (1-30) | When a therapy is deleted while a complaint about it is open, its recordings are kept for at most this long. |
| `RECORDING_COMPLAINT_HOLD_MAX_DAYS` | `90` (1-365) | The longest a complaint can keep a recording past the date it was due to be deleted. Shown in the privacy policy. |
| `RECORDING_DAILY_ROOM_ENABLE_FOR_START` | `false` | Sets Daily's room `enable_recording` around the REST start. Leave it off until SCRUM-317 proves it's needed and that `null` clears it. |
| `RECORDING_RECONCILE_ENABLED` | `true` | The reconciler's kill switch, for incidents only. Retention and deferred deletions don't depend on it: the hourly `recordings:sweep` deletes recordings past their due date and deferred withdrawals, deletes and erasures once nothing holds them (SCRUM-494). |
| `RECORDING_DOWNLOAD_HOSTS` | `daily.co` | The hosts Daily's download link (and its redirects) may use. Https only; subdomains are allowed. Never leave it empty. |
| `VIDEO_ROOM_PREFIX` | app name + env + host | The Daily room name prefix. The reconciler only acts on rooms with this prefix. Set it explicitly in production. |

`QUEUE_CONNECTION` also matters. The copy-in runs on the `recordings` connection, which uses the default connection's
backend. With `sync` it runs inline. With `database` (Docker) it needs the `queue-recordings` worker.

## Try it locally on the fake provider

The fake provider records nobody. Its "recording" is the bundled one-second silent file
`resources/recording/fake-silent.m4a`. Everything else is real: consent, the broadcasts, the jobs, the copy-in to the
disk, streaming, deletion and the logs. Never use the fake outside local.

### Setup

1. In `.env.docker`, set:
   ```
   VIDEO_PROVIDER=fake
   RECORDING_ENABLED=true
   ```
2. Recreate the containers that read it: `docker compose up -d --force-recreate php queue`. The queue container runs
   these Supervisor programs (`docker/queue/supervisord.conf`):
   - `queue-worker`: `urgent,default`, which covers the start and stop jobs and the consent-window expiry;
   - `queue-urgent`: `urgent` only, so a withdrawal's or a delete's `DeleteWithdrawnSessionRecordingsJob` (urgent
     queue) never waits behind default-queue work;
   - `queue-recordings`: `queue:work recordings --queue=recordings`, which runs the copy-in;
   - `scheduler`: `recordings:reconcile` every 5 minutes and `recordings:sweep` hourly.

   Check the recordings worker is up with `docker compose exec queue supervisorctl status`. The `reverb` container
   must also be running, because the indicator updates over websockets.
3. If your database was seeded before SCRUM-494, add the demo data with:
   `docker compose exec -u www-data php php artisan db:seed --class=SessionRecordingDemoSeeder`
   Use `-u www-data` so the stored file is readable by the app. Don't use `migrate:fresh` if you care about your
   current local data.
4. Set `VIDEO_PROVIDER` and `RECORDING_ENABLED` back afterwards.

### Test data

Seeded by `database/seeders/SessionRecordingDemoSeeder.php`, which `DatabaseSeeder` calls last. It only runs on
local/testing. The password is `password` for both accounts.

| Username | Who |
|---|---|
| `recording_demo_client` | Recording DemoClient, an adult (34), the therapy's client. |
| `recording_demo_counsellor` | Dr. Recording DemoCounsellor, an adult (42), verified, the therapy's counsellor. |

**"Recording Demo Therapy"** is a 1:1, adult, non-anonymous, private therapy between them. It has two sessions:

- **"Recording Demo Session"**: held yesterday 10:00-11:00. Its fake call has ended, and it has **one stored
  recording**:
  - status `available`;
  - provider `fake`, with its provider copy already deleted;
  - one second long;
  - due for deletion `RECORDING_RETENTION_DAYS` after it was made;
  - both people's agreement recorded, through `SessionRecordingConsent::record()`;
  - the file is on the `session_recordings` disk.
- **"Recording Demo Live Session"**: online and in progress from seed time until two hours later. Use it to record
  live.

**Reset the demo:** re-run `docker compose exec -u www-data php php artisan db:seed --class=SessionRecordingDemoSeeder`.
It never adds a second set of accounts, but it repairs what QA uses up:
- the stored recording deleted (by Delete, a withdrawal or the sweep) -> a fresh stored recording in a new
  "Recording Demo Session", held yesterday, with both agreements;
- its file gone from the disk (for example, storage was cleared) -> the file is put back;
- the live session withdrawn in, at the ask limit, or no longer in progress -> a fresh "Recording Demo Live Session".

Otherwise a re-run changes nothing.

**If playback says "This recording can't be played right now" after a fresh seed:** the container's first boot seeds
as root, after the storage permissions pass, so the file can be left unreadable to the app. Run
`docker compose restart php`, which runs the permissions pass again.

### URLs

| What | Where |
|---|---|
| The call | `/therapies/{id}/chat` for "Recording Demo Therapy", then "join video". |
| The therapy page's "Session recordings" card, next to "Your notes" | `/therapies/{id}` |
| "What we hold about you" | `/profile/your-data` ("Session recordings" section, shown when you are in at least one) |
| The admin report page | `/administrator/reports/{report}` (from `/administrator/reports`) |
| The content access log | `/administrator/content-accesses` (super admin `mr_robertamoah`) |
| The privacy policy | `/privacy#session-recordings` |

### 1. Play the seeded recording (one browser is enough)

1. Sign in as `recording_demo_client` and open "Recording Demo Therapy" (`/therapies/{id}`). The "Session recordings"
   card lists one recording: yesterday's date, "Under a minute", and its deletion date.
2. Press **Play**. A player opens and plays one second of silence. In devtools, the stream request
   (`/recordings/{id}/stream?...`) returns `206` (or `200`) with `audio/mp4`, `Content-Disposition: inline` and
   `Cache-Control: private, no-store`. There's no download control.
3. Do the same as `recording_demo_counsellor`. They see and can play the same recording.
4. Open `/profile/your-data` as either person. "Session recordings" says "You are in 1 session recording", with its
   deletion date and a Delete button.
5. Set `RECORDING_ENABLED=false` and recreate the php container. The therapy page's card disappears and playback is
   refused, but Your Data still lists the recording and Delete still works. Set it back.

### 2. Record live (two browsers)

Use two browser profiles: the counsellor in one, the client in the other. On the fake provider the two browsers don't
see or hear each other, but both are in the same server-side call, so everything to do with recording reaches both.

1. Both open "Recording Demo Therapy" → chat (`/therapies/{id}/chat`) → **join video** on "Recording Demo Live
   Session".
2. The counsellor sees **Ask to record** ("Audio only, and only if you both agree."). The client doesn't. The
   counsellor presses it. Both see a grey "Asking to record…" indicator and a **"Record this call?"** dialog with the
   versioned wording, including the retention days. "Agree" and "Don't record" are equal buttons, and neither has
   focus.
3. Both press **Agree**. Within a few seconds both see the red **Recording** indicator (start job → fake start →
   `recording`, sent over Reverb with a higher `version`).
   - Variant: the client presses "Don't record" (or nobody answers). Nothing is sent. After
     `RECORDING_CONSENT_WINDOW_SECONDS` (120 s) the request ends for both, the same way whoever did or didn't answer.
     The counsellor's ask button comes back after the pause, up to the ask limit.
4. **Stop it, keeping the recording.** A 1:1 call has no "end call for everyone" button: "leave call" only takes you
   out, and recording carries on (the consent wording says so). Ending the call stops the recording and keeps it:
   - From either person's browser console, end the call:
     `axios.post(route('sessions.video.end', <live session id>))`. The id is in the URL of the call's join request (`/sessions/{id}/video/join` in devtools → Network).
     This is what the SCRUM-493 QA did.
   - Or, once the session's end time has passed (two hours after seeding), end the session from the chat page. That
     queues the same stop.

   The recording becomes `processing`. The copy-in runs on the `queue-recordings` worker, stores the file, checks its
   size and SHA-256, makes it `available`, sets its due date and deletes the fake's copy (`provider_deleted_at`).
   Reload `/therapies/{id}`: the card now lists two recordings.
5. **Withdraw instead (deletes).** In a fresh call, while recording, either person presses **Stop recording for this
   session** and confirms. Both see recording turn off. Recording can't be asked for again in that session
   (`canAsk` is false). What was recorded is deleted by `DeleteWithdrawnSessionRecordingsJob` on the urgent queue,
   with reason `consent_withdrawn`.

### 3. Delete

On the therapy page's card or in Your Data, press **Delete** and confirm. The confirm text says it deletes every
recording of that session, for both people, and that recording can't be asked for again in that session.

**A participant's delete is a withdrawal.** It writes that person's WITHDRAW consent row (reason
`participant_request`). Every recording of the session goes, for both people. When no complaint about the session or
its therapy is open and the person isn't suspended, a participant's delete -- the client's or the counsellor's -- is
immediate: the row is set to be deleted at once and the file goes within seconds (`DeleteWithdrawnSessionRecordingsJob`,
urgent queue). Otherwise it can be deferred (see "The complaint hold and the deferral rules").

**A person's account erasure deletes the session's recording for the other person too.** Closing an account (or the
later anonymisation) withdraws every session the person was recorded in, with reason `account_erased`. A recording is
shared by both people, not copied, so every recording of those sessions goes for the other participant as well (deferred
under the same rules as a delete). Consent rows are never deleted; erasure adds withdraw rows.

### 4. Complaint review, the hold and the access log

1. As `recording_demo_client`, report the therapy from its page (the actions panel → "make a report").
2. As `mr_robertamoah`, open `/administrator/reports` → the report. Under the title, an amber note says
   **"Holding 1 session recording"** (or more, if you recorded live). If the report names nobody, record
   Dr. Recording DemoCounsellor as the reported person. The complaint-review unlock needs a named person, just like
   confidential messages.
3. The page now lists the session's recordings, with the note that each play is recorded. Press **Play**. One row is
   added to `/administrator/content-accesses` (resource `session_recording`, subject the session). Playing again adds
   another row.
4. **M1 (a counsellor's delete under a complaint).** While the report is open, the counsellor deletes the recording:
   it is **deferred**. Any withdrawal by someone other than the client is, while a complaint holds the session -- here
   the counsellor is also the reported person. The row is marked `withdrawal_pending_at` and only they see it, as "Set
   to be deleted" (**D3**). The client no longer sees it on the therapy page. The admin can still play it (**D1**).
   Resolve or dismiss the report: the reconciler's next run (within 5 minutes) or the hourly `recordings:sweep`,
   whichever comes first, deletes it with reason `consent_withdrawn`.
5. A client the report doesn't name still deletes immediately (reset the demo first, step "Reset the demo" above).
6. **D4 (the client as the reported person).** Reset the demo. As `recording_demo_counsellor`, report the therapy;
   as `mr_robertamoah`, record **Recording DemoClient** as the reported person. Now the client's Delete is **deferred**
   too (`withdrawal_pending_at`; the client sees "Set to be deleted", the counsellor no longer sees it). Resolve the
   report and it is deleted as in step 4. The same deferral applies to anyone whose whole account is suspended.

### What success looks like

- Nothing about recording appears anywhere while `RECORDING_ENABLED` is off, except existing recordings in Your Data,
  which can still be deleted.
- Nobody can be recorded without both of them pressing Agree to the wording on screen. A stale wording version gets
  `409 wording_changed`.
- Both people see the same indicator state, and it is never more than 40 s out of date (the re-sync).
- Broadcasts carry only `{status, version}`, never who asked, agreed, declined or withdrew.
- A finished recording ends up `available` on our disk, with the provider's copy deleted.
- Only the two participants, and an uninvolved administrator through an open complaint (logged), can play it. Every
  refusal is the same 404.
- Deleting, withdrawing and erasing remove it for both people. Recording can't be asked for again in that session.
- Nothing is kept past its due date, except while a complaint holds it, and never past the hold limit.

## The complaint hold and the deferral rules

"An open complaint" (`RecordingComplaintHold`) is a report with status `open` or `under_review` about the session
itself or its 1:1 therapy. Deleted sessions and therapies count. A report about a person, a post or a discussion holds
nothing.

- **The hold:** while a complaint is open, the recording is not deleted by expiry, retention or the therapy-deletion
  rule. The hold has a cap, `RECORDING_COMPLAINT_HOLD_MAX_DAYS` (90) past the date the recording was due to go (the
  earlier of `expires_at` and a deferred withdrawal's `withdrawal_pending_at`). After that it is deleted even with the
  complaint open. The sweep and the reconciler both use `RecordingComplaintHold::scopeHolding`.
- **Participants can't play a recording past its due date**, even while it is held. Only the complaint review can.
- **Deleting a therapy:** with no open complaint, its recordings are deleted at once (`therapy_deleted`). With one,
  they are kept, but their expiry is brought forward to at most `RECORDING_DELETED_THERAPY_RETENTION_DAYS` (7), and
  only the complaint review can play them. An uninvolved administrator who ticks "Also delete this therapy's
  recordings now" deletes them at once whatever the complaint says (`admin_deleted`), and that is logged.
- **Who overrides a hold:** the administrator's "delete now", and the client's own withdrawal or delete -- unless the
  client is the reported person of a complaint holding the session, or their account is suspended (**D4**). A
  withdrawal or delete by anyone else while a complaint is open is deferred, and so is any withdrawal or delete by an
  account-suspended person, complaint or not. A deferred deletion goes once nothing holds the recording (the
  reconciler, or the hourly sweep), and never later than the hold cap.

The user's decisions from SCRUM-493 (2026-12-05):

- **D1:** an administrator reviewing the complaint may play a recording whose deletion is deferred
  (`withdrawal_pending_at`). Participants can't. A recording with `admin_delete_requested_at` can't be played by
  anyone.
- **D2:** a suspended account can withdraw and delete. Both routes are on the suspension allow-list. "What we hold
  about you" stays closed to a suspended account; instead the suspended page lists their recordings, with Delete only.
- **D3:** a row that is set to be deleted shows only to the person who caused it: their own withdrawal, delete or
  erasure, or (for a kept deleted-therapy row) the person who deleted the therapy. The therapy page never lists these
  rows.
- **D4:** a delete or withdrawal is deferred until nothing holds the recording when the person is account-suspended,
  or when an open complaint holding the session names them as the reported person. This applies to the client too.
  Erasure follows the same rule.

## Deferred items and open follow-ups

- **TT-3.4h / SCRUM-495 (blocked: the deployment decision, SCRUM-317, SCRUM-364):** production object storage for
  `session_recordings` (private S3 or S3-compatible, encrypted, with a lifecycle backstop), and Daily writing straight
  to our bucket if we move to AWS (Daily's `recordings_bucket` is AWS S3 or OCI only, not DigitalOcean Spaces). If
  Daily's Healthcare add-on is used, Daily-hosted recording is off and the bucket is required.
  - If recordings are ever written straight to our storage, the privacy policy's "held for a short time by Daily"
    sentence changes.
  - Also deferred to TT-3.4h: an allow-list of disks a `RecordingArtifact::onDisk` may name, ranged S3 reads for the
    stream, a concurrency cap on the stream route, and Chime capture, if Chime stays.
- **SCRUM-317 (live provider checks):** see "Session recording" in
  `documentation/operations/video-real-provider-checklist.md`, which comes from "Open items for SCRUM-317" in
  `session-recording-providers.md`. It covers:
  - who can start a recording;
  - `enable_recording` and clearing it;
  - `instanceId`;
  - webhooks and their signature;
  - the download host;
  - the 90-minute download time;
  - that provider deletion really deletes;
  - the audio-only output;
  - `maxDuration`;
  - the reconciler's list and find calls.
- **SCRUM-364 (legal review):** the privacy policy's "Session recordings" section (`legal.privacy.recordings.*`), the
  consent dialog (`video.recording.consent.v2026_12_04.*`) and the lists' wording (`recordings.*`). Recording stays
  off until it is done.
  - Before a second language ships, the consent wording must be review-gated (it lives in the ungated `video` group;
    noted on SCRUM-486).
- **No Daily webhook endpoint yet.** No slice built one, so the reconciler (every 5 minutes) is what notices Daily's
  state changes. The webhook-verification rules are written down (SCRUM-489) for when it is added.
- **Open product question (SCRUM-493):** an administrator's complaint-review plays are not listed in a participant's
  "When the TalkTherapy team opened your content", because listing them would reveal that a complaint is under way.
  Super administrators see them in the content access log. Whether transparency should win is still open.
- **A harmless 422 after the call ends (follow-up).** When a call is ended (`sessions.video.end`), the
  `not_recording` broadcast makes the panel refresh `GET /sessions/{id}/video/recording` once more. The person is no
  longer in the call, so it answers 422 ("Join the video call to answer."). `useSessionRecording.js` already swallows
  the error, and nothing on screen changes; only devtools shows the failed request. Avoiding it means either knowing
  the call ended before the broadcast arrives, or the endpoint answering the idle state to someone who just left. Both
  are left for a follow-up.
- **No withdraw control for a deleted therapy's sessions in the call panel.** The endpoint allows it; Your Data's
  Delete covers it.

## Where it lives

- Config: `config/video.php` (`recording`), `config/filesystems.php` (`session_recordings`), and `config/queue.php`
  (the `recordings` connection).
- Toggle and rules: `app/Support/SessionRecordingFeature.php` and `app/Support/RecordingComplaintHold.php`.
- Actions: `app/Actions/Recording/*`. Jobs: `app/Jobs/*SessionRecording*`.
- Providers: `app/Services/Daily/DailyRecordingProvider.php` and `app/Services/Fake/FakeRecordingProvider.php`.
- UI:
  - the call panel: `resources/js/Components/VideoRecordingIndicator.vue`, `VideoRecordingControls.vue` and
    `Composables/useSessionRecording.js`;
  - the lists: `SessionRecordingsCard.vue`, `SessionRecordingsList.vue` and `YourDataRecordings.vue`.
- Wording:
  - `lang/en/video.php` (`recording.*`);
  - `lang/en/recordings.php`;
  - `lang/en/legal.php` (`privacy.recordings.*`);
  - `lang/en/therapy.php` (`recordings.*`).
- Tests: `tests/Feature/SessionRecording*Test.php` and `tests/js/recordingPolicy.test.mjs`.
- Operations:
  - `documentation/operations/session-recording-providers.md`;
  - `documentation/operations/production-checklist.md` (the "Session recording" items);
  - `documentation/operations/monitoring.md`;
  - `documentation/operations/video-real-provider-checklist.md`.
