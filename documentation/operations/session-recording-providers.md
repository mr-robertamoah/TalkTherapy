# Session recording: provider research (SCRUM-488, TT-3.4a)

Desk research for SCRUM-29 (session recording with two-party consent), done 2026-12-04 from the
providers' official documentation. Docs only, no feature code. There are no sandbox credentials
yet, so nothing here was checked against a live account: every claim below is what the docs say,
and anything the docs don't settle is marked **UNVERIFIED** and listed under
[Open items for SCRUM-317](#open-items-for-scrum-317-live-verification).

Context (user decisions, 2026-12-04; see the SCRUM-29 entry in `documentation/decision-log.md`):
1:1 adult sessions only, audio only, both people consent per session, any withdrawal stops the
recording and deletes it, built behind `RECORDING_ENABLED` (off) until SCRUM-364 covers the
recording wording. Our copy lives on a private `session_recordings` disk; production object storage
is TT-3.4h (SCRUM-495), blocked on the deployment decision. Chime recording is unsupported until
then (`UnsupportedRecordingProvider`).

The codebase today: no participant is ever a Daily owner (`is_owner: false`, SCRUM-380), every
token has `permissions.canAdmin: false` (SCRUM-379), and neither the room nor any token carries
`enable_recording` (`app/Services/Daily/DailyVideoProvider.php`, pinned by `DailyVideoProviderTest`).

> **Hard rule (SCRUM-490): one Daily domain and API key per environment; never run SCRUM-317 live tests against a
> production Daily account.** The reconciler (`ReconcileSessionRecordingsAction`) only touches recordings in rooms with
> its environment's prefix (`VIDEO_ROOM_PREFIX`) that also exist in its own database, but that is a backstop, not
> permission to share an account.

## Summary

| # | Question | Answer | Confidence |
|---|----------|--------|------------|
| 1 | Can a non-owner, `canAdmin:false` participant start a recording once the room has `enable_recording`? | The docs contradict each other. The recording guide says a room-level `enable_recording` "allow[s] any participant to start a recording"; the permissions type says `canAdmin` `'streaming'` is what lets a participant "start and stop cloud recordings". Treat it as **yes, they can** until a live test proves otherwise: never put `enable_recording` on a token, keep it off the room except while a consented recording is running, and police every recording through webhooks and the reconciler. | Low (UNVERIFIED, docs conflict) |
| 1b | Can `enable_recording` be unset on a room later? | The update-room schema marks `enable_recording` `nullable: true`, so `{"properties": {"enable_recording": null}}` should clear it. The docs never say so in prose, and the SCRUM-488 ticket assumed it can't be switched off. | Medium (schema only; UNVERIFIED in practice) |
| 2 | REST start/stop and audio-only type | `POST /rooms/:name/recordings/start` with `{"type": "cloud-audio-only", "instanceId": "<uuid>", "maxDuration": ...}` → `200 {"status": "sent"}` (asynchronous). `POST /rooms/:name/recordings/stop`. Output is one `.m4a` file. | High (start); Medium (stop body/instanceId not documented for REST) |
| 3 | Webhooks | `recording.started`, `recording.ready-to-download`, `recording.error`; one domain-wide webhook created with `POST /webhooks`; HMAC-SHA256 with a base64 secret over `X-Webhook-Timestamp + "." + body`, base64 digest in `X-Webhook-Signature`. Duplicates possible; dedupe on event `id`. | High (scheme); Medium (exact bytes signed, no documented timestamp tolerance) |
| 4 | Recordings API | `GET /recordings` (`room_name`, `limit`, `starting_after`/`ending_before`), `GET /recordings/:id` (status `finished`/`in-progress`/`canceled`), `GET /recordings/:id/access-link?valid_for_secs=900..43200` (own-S3 links capped at 3600 s), `DELETE /recordings/:id`. Default retention at Daily: not documented. | High; retention UNVERIFIED |
| 5 | `recordings_bucket` | Amazon S3 (`storage_provider: aws`, IAM role via `assume_role_arn`, versioning required) or OCI Object Storage (`oci`, not self-serve). No S3-compatible endpoint option, so **not DigitalOcean Spaces**. | High |
| 6 | Chime capture | `CreateMediaCapturePipeline` → S3 bucket only, audio-only via `Audio.MuxType: AudioOnly`, 5-second MP4 chunks; a Media Concatenation Pipeline makes one file after the capture stops; one capture pipeline per meeting; same AWS account for both pipelines and the bucket. | High |
| 7 | Pricing | Daily audio-only recording $0.005 per recorded minute (not per participant). Chime: audio capture $0.0017/min + concatenation $0.002/min per stream, plus S3. Daily's Healthcare (HIPAA + BAA) add-on is listed at $500/month and disables Daily-hosted recording storage. | High (list prices on 2026-12-04) |

**What changes the plan:** (a) question 1 is not settled by the docs, so slice c's Daily adapter
must assume a browser *could* start a recording and must make that harmless; (b) the room setting
probably *can* be cleared, which gives a cleaner "on only while recording" window than the ticket
assumed; (c) if the platform takes Daily's HIPAA (Healthcare) add-on, Daily won't hold recordings
at all, so Daily recording would also wait on TT-3.4h's AWS (or OCI) bucket decision.

---

## 1. Who can start a recording on Daily

What the docs say:

- "Set `enable_recording` to `"cloud"` at the room level to allow any participant to start a
  recording ... To restrict who can start recording to specific participants, set
  `enable_recording` on their meeting tokens instead." `cloud-audio-only` is enabled "the same
  pattern as `cloud`".
  <https://docs.daily.co/docs/guides/features/recording>
- "Recording must be enabled on the room or meeting token (via `enable_recording`) before
  `startRecording()` will work."
  <https://docs.daily.co/docs/daily-js/features/recording>
- `DailyParticipantPermissions.canAdmin` allowed values: `'participants'`, `'streaming'` ("Can
  start and stop cloud recordings and live streams"), `'transcription'`; `false` grants none.
  <https://docs.daily.co/reference/daily-js/types/daily-participant-permissions>
- Meeting owners (`is_owner: true`) get elevated privileges, including starting or stopping a live
  stream. <https://docs.daily.co/docs/guides/privacy-and-security/controlling-who-joins-a-meeting>
- Token property `start_cloud_recording` (paid plans) starts a cloud recording automatically when
  the token holder joins; it needs `enable_recording` on the room or token.
  <https://docs.daily.co/reference/rest-api/meeting-tokens/create-meeting-token>
- Room `enable_recording` is `nullable: true` in the create-room and update-room schemas.
  <https://docs.daily.co/reference/rest-api/rooms/create-room>,
  <https://docs.daily.co/reference/rest-api/rooms/update-room>
- `recording.started` webhooks carry `started_by` (the participant id that started it).
  <https://docs.daily.co/reference/rest-api/webhooks/events/recording-started>

**Answer:** the two statements ("any participant" vs. `canAdmin: 'streaming'`) can't both be fully
true; `canAdmin` might gate it, or the room setting might override it. **UNVERIFIED**, so the safe
assumption is that once the room has `enable_recording`, our `canAdmin:false` participants *can*
call `startRecording()` from the browser (a modified client, not our UI).

**Is room `enable_recording` needed for the REST start at all?** Not stated for
`POST /rooms/:name/recordings/start`; the "must be enabled" sentence is written for daily-js.
**UNVERIFIED.** If the REST start works with neither room nor token enabled, the property never
needs to be set and question 1 goes away.

**How to make sure only our server starts it (design for slice c, TT-3.4c):**

1. Never put `enable_recording` (or `start_cloud_recording`) on any meeting token. Keep the
   existing room/token "never recording" tests, add the token one (already in TT-3.4c's ACs).
2. Prefer starting with the REST API and **no** room property. Only if SCRUM-317 shows the REST
   start needs it: set `enable_recording: "cloud-audio-only"` on the room with update-room
   immediately before the REST start, and clear it (`null`) as soon as `recording.started` or the
   reconciler confirms the start (and in every stop/withdraw/end path). That keeps the window in
   which a browser could start one to seconds, and only after both people have consented. Room
   values only accept recording types, so even then nobody can start a video recording.
3. Always pass our own `instanceId` (the recording row's UUID). A `recording.started` webhook, or a
   reconciler listing, for our room with an instance or recording id we don't hold, or at a time we
   didn't start one, is an unauthorized recording: stop it at once and delete it
   (`DELETE /recordings/:id`). The reconciler's "delete any provider recording with no matching
   recording of ours" (TT-3.4c) is the backstop if the webhook is lost.
4. Do not rely on `started_by` to prove it was us: what it holds for a REST start is not
   documented (**UNVERIFIED**).

## 2. Starting and stopping from the REST API

- `POST https://api.daily.co/v1/rooms/{room_name}/recordings/start`, body `DailyStreamingOptions`:
  `type` (`cloud` | `cloud-audio-only` | `raw-tracks`, default `cloud`), `instanceId` (UUID),
  `maxDuration` (seconds; default 15000 = ~4 h 10 min per the schema text "15000 seconds (3
  hours)" -- the docs' own arithmetic is off, so always pass it explicitly), `minIdleTimeOut`
  (default 300 s; "it typically takes an additional 1-3 minutes" to shut down after), `layout`,
  `audioBitrate`, `dataOutputs`. Response `200 {"status": "sent"}`, i.e. asynchronous: the start is
  only confirmed by `recording.started` (webhook or daily-js event), or by the recording appearing
  in `GET /recordings?room_name=`.
  <https://docs.daily.co/reference/rest-api/rooms/recordings/start>
- `POST https://api.daily.co/v1/rooms/{room_name}/recordings/stop` → `200 {"status": "sent"}`. The
  REST page documents no body; daily-js `stopRecording({instanceId})` stops a specific instance and
  omitting it stops the default instance. Whether the REST stop accepts `instanceId` is
  **UNVERIFIED**; for a 1:1 with one recording at a time, stopping the default instance is enough,
  but then do not pass a custom `instanceId` unless the REST stop is proven to take one -- or pass
  one and confirm the stop works (SCRUM-317).
  <https://docs.daily.co/reference/rest-api/rooms/recordings/stop>,
  <https://docs.daily.co/reference/daily-js/instance-methods/stop-recording>,
  <https://docs.daily.co/docs/guides/features/live-streaming/multi-instance>
- Audio-only: `type: "cloud-audio-only"` -- "server-side audio-only recording", an audio-only
  MPEG-4 file (`.m4a`), "no video composition charges", layouts don't apply. Calls up to three
  hours. Only participants with an active mic or camera are recorded.
  <https://docs.daily.co/docs/guides/features/recording>,
  <https://docs.daily.co/reference/daily-js/instance-methods/start-recording>
- Paid plans only. Concurrent recordings in one room need distinct `instanceId`s, up to the
  domain's `max_streaming_instances_per_room`.

**For TT-3.4c:** start = update-room (only if needed) + REST start with
`type: cloud-audio-only`, explicit `maxDuration` (session length plus margin), and our UUID; state
`starting` until confirmed. Stop = REST stop; state `processing` until `recording.ready-to-download`
or the reconciler sees `finished`/`canceled`.

## 3. Webhooks

- One webhook per URL for the whole domain ("Webhook events are sent for all rooms on your
  domain"), created with `POST /webhooks` `{url, eventTypes, hmac?, basicAuth?, retryType?}`. Daily
  first POSTs a **signed** `{"test":"test"}` and needs a `200` within 8 s (no retries). Pass our
  own base64 `hmac` so that first request can be verified too.
  <https://docs.daily.co/reference/rest-api/webhooks>,
  <https://docs.daily.co/reference/rest-api/webhooks/create-webhook>
- Events: `recording.started` (`recording_id`, `instance_id`, `started_by`, `start_ts`,
  `layout`, `action`; **no `room_name` in the documented payload**),
  `recording.ready-to-download` (`recording_id`, `room_name`, `status: finished`, `duration`,
  `s3_key`, `start_ts`; sent when a recording finishes with non-zero duration),
  `recording.error` (`instance_id`, `room_name`, `error_msg`, `action`). Common fields `version`,
  `type`, `id`, `payload`, `event_ts`.
  <https://docs.daily.co/reference/rest-api/webhooks/events/recording-started>,
  <https://docs.daily.co/reference/rest-api/webhooks/events/recording-ready-to-download>,
  <https://docs.daily.co/reference/rest-api/webhooks/events/recording-error>
- Signature: `X-Webhook-Signature` = base64( HMAC-SHA256( base64decode(hmac),
  `X-Webhook-Timestamp + "." + body` ) ). Daily's sample signs `JSON.stringify(event)`; in PHP
  verify against the **raw request body** with `hash_equals`. That the raw body is byte-identical
  to what Daily signed is **UNVERIFIED** (SCRUM-317). The docs set no timestamp tolerance: reject
  anything older than ~5 minutes ourselves, and dedupe on the event `id`. Optional `basicAuth` adds
  a second shared secret in `Authorization: Basic`.
- Delivery: roughly ordered, duplicates possible, `200` expected quickly. `circuit-breaker`
  (default) disables the webhook after 3 failed attempts until re-activated; `exponential` retries
  each event up to 5 times over ~13 minutes and never disables. Prefer `exponential`.
- Webhooks need a card on the account.

**For TT-3.4c/d:** the webhook is a *trigger* only (it dispatches the reconcile/ingest job for that
recording); the scheduled reconciler is the source of truth and runs first. Verify signature and
timestamp before anything, answer `200` fast, do the work in a queued job. Because
`recording.started` has no room name, match it by `instance_id`/`recording_id`; an unknown id
triggers the "unauthorized recording" path in section 1. Webhook URL, `hmac` secret and
`basicAuth` go in env vars (both `.env` and `.env.docker`), never in the repo.

## 4. Recordings API, access links, deletion

- `GET /recordings` -- params `limit`, `starting_after`, `ending_before`, `room_name`; items have
  `id`, `room_name`, `start_ts`, `status`, `max_participants`, `duration`.
  <https://docs.daily.co/reference/rest-api/recordings/list-recordings>
- `GET /recordings/:id` -- `status` is `finished`, `in-progress` or `canceled`; `duration` absent
  while in progress; also `s3key`, `mtgSessionId`.
  <https://docs.daily.co/reference/rest-api/recordings/get-recording>
- `GET /recordings/:id/access-link?valid_for_secs=` -- `download_link` (signed URL) and `expires`
  (authoritative). `valid_for_secs` 900 to 43200; recordings in your own S3 bucket are capped at
  3600 s (`validity_capped: true`). Use the URL exactly as returned (re-encoding breaks the
  signature), never store it, read the host from the response. With a customer bucket,
  `allow_streaming_from_bucket` decides `Content-Disposition` inline vs attachment.
  <https://docs.daily.co/reference/rest-api/recordings/get-recording-link>,
  <https://docs.daily.co/docs/rest-api/access-links>
- `DELETE /recordings/:id` → `{deleted: true, id, s3_bucket, s3_region, s3_key}`.
  <https://docs.daily.co/reference/rest-api/recordings/delete-recording>
  For a recording in **our own** S3 bucket, Daily's documented IAM policy grants no
  `s3:DeleteObject`, so the API delete presumably only drops Daily's record and we must delete the
  object ourselves (**UNVERIFIED**).
  <https://docs.daily.co/docs/guides/features/recording/custom-s3-storage>
- **Default retention in Daily's storage: not documented** (the pricing page only gives
  "Additional storage rate: $0.003/min" for cloud video). **UNVERIFIED**; it doesn't matter to the
  design because we copy in and delete Daily's copy straight away.

**For TT-3.4c/f:** ingest = access-link (900 s) → stream the download to the `session_recordings`
disk → check size/duration → `DELETE /recordings/:id` → record `provider_deleted_at`. The
reconciler pages `GET /recordings?room_name=` for each room with a recording in a non-final state,
plus a periodic sweep of recent recordings (by `starting_after`) to catch unknown ones; anything
without a matching row is stopped (if `in-progress`) and deleted. Playback never uses Daily's
link: it is our own ≤5-minute signed route streaming from our disk.

## 5. Custom storage (`recordings_bucket`)

- Room/domain property `recordings_bucket`: `storage_provider` `aws` (default) or `oci`;
  `bucket_name`, `bucket_region`; `assume_role_arn` (AWS only, required -- Daily assumes an IAM
  role in our account); `namespace` (OCI only); `allow_api_access`; `allow_streaming_from_bucket`.
  <https://docs.daily.co/reference/rest-api/rooms/create-room>
- AWS bucket must have **versioning enabled**; IAM policy grants Put/Get/List/multipart actions.
  "Daily does not store the recording on its own servers at any point" with a custom bucket.
  <https://docs.daily.co/docs/guides/features/recording/custom-s3-storage>
- OCI "is not self-serve -- it starts with a request to Daily support".
  <https://docs.daily.co/docs/guides/features/recording/custom-oci-storage>
- **No endpoint/S3-compatible option exists** in the schema, and the AWS path needs an IAM role,
  which DigitalOcean Spaces and similar don't have. So `recordings_bucket` **cannot** write to DO
  Spaces. (High confidence from the schema; not asked of Daily support.)
- HIPAA (Healthcare add-on): "Recordings are restricted to local storage or a customer-managed
  bucket -- Daily's cloud storage is disabled"; `cloud-audio-only` is HIPAA-eligible only with a
  customer-managed bucket. HIPAA mode also randomizes room names (our names are already opaque).
  <https://docs.daily.co/docs/guides/privacy-and-security/hipaa>

**For TT-3.4h:** if storage ends up on DO Spaces (or anything not AWS/OCI), Daily writes to its own
storage and we copy in (the TT-3.4c path); if AWS S3 is chosen, Daily can write straight to our
bucket and the adapter's artifact step becomes "read from our bucket" (already in TT-3.4h's ACs).
New: **if the platform enables Daily's Healthcare add-on, the copy-in-from-Daily path stops
working** (Daily storage disabled), so Daily recording then also needs the AWS/OCI bucket. That
choice belongs with the deployment decision.

## 6. Chime SDK media capture

- `CreateMediaCapturePipeline` (`SourceType: ChimeSdkMeeting`, `SinkType: S3Bucket`, `SinkArn` =
  bucket ARN, optional KMS via `SseAwsKeyManagementParams`/`SinkIamRoleArn`, idempotent
  `ClientRequestToken`). The service adds an attendee that joins and captures the meeting. "All
  media capture pipelines save their data to an Amazon S3 bucket that you create"; one capture
  pipeline per meeting.
  <https://docs.aws.amazon.com/chime-sdk/latest/APIReference/API_media-pipelines-chime_CreateMediaCapturePipeline.html>,
  <https://docs.aws.amazon.com/chime-sdk/latest/dg/capture-pipe-config.html>,
  <https://docs.aws.amazon.com/chime-sdk/latest/dg/create-capture-pipe.html>
- Audio only: `ChimeSdkMeetingConfiguration.ArtifactsConfiguration.Audio.MuxType = AudioOnly`
  (others: `AudioWithActiveSpeakerVideo`, `AudioWithCompositedVideo`), with Video and Content
  disabled. The audio folder holds 5-second MP4 chunks of the mixed meeting audio.
  <https://docs.aws.amazon.com/chime-sdk/latest/APIReference/API_media-pipelines-chime_AudioArtifactsConfiguration.html>,
  <https://docs.aws.amazon.com/chime-sdk/latest/dg/configure-audio.html>
- A Media Concatenation Pipeline joins the chunks into one file per artifact type and writes it to
  S3; it can be created early but "only starts concatenating when the capture pipeline stops".
  Capture pipeline, concatenation pipeline and bucket must be in the same AWS account.
  <https://docs.aws.amazon.com/chime-sdk/latest/dg/create-concat-pipe.html>
- State changes come as EventBridge events (`Chime Media Pipeline State Change`, e.g.
  `chime:MediaPipelineInProgress`, `...Deleted`, `...TemporaryFailure`), routable to SNS/SQS --
  not an HTTP webhook to our app. <https://docs.aws.amazon.com/chime-sdk/latest/dg/media-pipe-events.html>
- AWS places the consent/notification duty on us explicitly.
  <https://docs.aws.amazon.com/chime-sdk/latest/dg/media-pipelines.html>

**Why Chime recording is unsupported until the AWS decision:** everything is S3-only in our own AWS
account (bucket, IAM, optional KMS, EventBridge/SQS for events), two pipelines per recording, and
the chunk/concatenate cycle -- none of which exists while "leave the aws work for now" stands.
`UnsupportedRecordingProvider` refuses; the eligibility gate (TT-3.4b) refuses recording when the
active provider is Chime.

## 7. Pricing (list prices, 2026-12-04)

| Item | Price | Source |
|------|-------|--------|
| Daily audio-only recording | $0.005 per recorded minute ("Discounts at scale") | <https://www.daily.co/pricing/video-sdk> |
| Daily cloud (video) recording | $0.01349 per recorded minute; "Additional storage rate: $0.003/min" | same |
| Daily recording billing basis | Per recorded wall-clock minute, not per participant | same (FAQ) |
| Daily Healthcare (HIPAA + BAA) add-on | $500/month | same |
| Chime audio capture (combined audio stream) | $0.0017 per minute | <https://aws.amazon.com/chime/chime-sdk/pricing/> (rate from AWS's pricing data feed for that page) |
| Chime concatenation | $0.002 per minute per media stream | same |
| Chime storage | S3 standard rates, our account | same |

Worked example: a 50-minute session recorded on Daily ≈ 50 × $0.005 = **$0.25**; on Chime ≈ 50 ×
($0.0017 + $0.002) = **$0.185** plus S3. Our own storage of an `.m4a` (Daily's AAC audio defaults to
160 kbps for cloud; audio-only bitrate not stated) is roughly 1 MB/min, so ~50 MB per session at
most for the 30-day default retention.

Note: the $500/month Healthcare add-on price conflicts with TT-3.1's earlier note that Daily's BAA
was cheap/self-serve; the doc's own text says the BAA is signed "at no additional cost" while the
pricing page lists the add-on. Not a recording decision, but worth rechecking with the deployment
decision.

---

## Design implications for slices b–h

- **TT-3.4b (SCRUM-489):** no change. Add a provider-capability check to the eligibility gate
  (Daily yes, Chime no, fake yes in local/testing). Store `provider_recording_id` and our
  `instance_id` (UUID) separately; the webhook's `recording.started` only gives ids.
- **TT-3.4c (SCRUM-490):** `DailyRecordingProvider::start()` = REST start with
  `type: cloud-audio-only`, our UUID as `instanceId`, explicit `maxDuration`; room
  `enable_recording` only if SCRUM-317 proves REST needs it, then set immediately before and
  cleared (`null`) right after. `listProviderRecordings()` pages `GET /recordings` (by room and
  by `starting_after`). The reconciler treats any provider recording with no matching row as
  unauthorized: stop if in progress, then delete. `deleteProviderCopy()` = `DELETE
  /recordings/:id`; a 404 counts as deleted. `artifact()` = access-link with
  `valid_for_secs=900`, then a streamed download.
- **TT-3.4c/d webhook (SCRUM-490/491):** new unauthenticated route (CSRF-exempt, throttled),
  HMAC-SHA256 over `timestamp.rawBody`, base64 secret from env, `hash_equals`, reject stale
  timestamps (~5 min), dedupe by event `id`, return `200` before work, dispatch the reconcile job.
  Configure `retryType: exponential`. The reconciler stays authoritative.
- **TT-3.4d (SCRUM-491):** withdrawal/end/remove → REST stop + clear room property (if set) +
  the shared delete path; a `ready-to-download` after deletion deletes Daily's copy (already in
  the ACs). Because the stop is asynchronous and the recording may only appear in
  `GET /recordings` later, the reconciler must keep looking for that room's recordings for a while
  after a withdrawal (until Daily reports `finished`/`canceled` and the copy is deleted).
- **TT-3.4f (SCRUM-493):** copy-in deletes Daily's copy straight away, so Daily's own retention
  never matters. Playback only from our disk. Built -- see "As built" below.
- **TT-3.4g (SCRUM-494):** privacy wording "held briefly at Daily before we copy it in" stays
  true only without the Healthcare add-on; with a customer bucket it would read "written straight
  to our storage". Add the section-1/2/3 UNVERIFIED items to the real-provider checklist.
- **TT-3.4h (SCRUM-495):** `recordings_bucket` is AWS S3 or OCI only -- not DO Spaces. If the
  Healthcare add-on is enabled, Daily recording needs that bucket too.

## As built: copy-in, playback and retention (SCRUM-493, TT-3.4f)

- **Copy-in** (`CopyInSessionRecordingAction`, queued as `CopyInSessionRecordingJob` when a recording reaches
  `processing` -- by `StopSessionRecordingAction`, or by the reconciler when it finds the provider's file ready -- and
  queued again by the reconciler for any left at `processing`): asks `status()` until the file is ready, takes
  `artifact()` (Daily: the 900-second access link, downloaded to a temporary file and never logged -- https only, to a
  host in `RECORDING_DOWNLOAD_HOSTS` (default `daily.co`), at most 3 https redirects to allowed hosts, aborted past 300 MB; the fake: the
  bundled one-second silent `.m4a`), stores it on `session_recordings` under a random name with the recording's prefix
  (`{session_id}/{recording_id}-`, so the delete path removes every attempt's file), checks the stored size and a SHA-256
  against what was fetched (and Daily's `Content-Length`, when sent), then moves the row `processing -> available` by a
  conditional update (still processing, not deleted, no path yet). If that update doesn't apply -- a withdrawal or delete
  won the race -- the stored file is deleted. Only then is `deleteProviderCopy()` called (`provider_deleted_at`); a
  failure there is left to the reconciler's step 2, which now also covers `available` rows. Re-checks
  `SessionRecordingFeature::isOn()` when it runs; the eligibility gate isn't run (it refuses once the session is over).
- **Due date:** on becoming available, `expires_at` = the earlier of `created_at` + `RECORDING_RETENTION_DAYS` and any
  date it already has; the hourly `recordings:sweep` uses the same rule for any processing/available row without one.
- **Queue:** the copy-in runs on its own `recordings` connection and queue (retry_after 900, job timeout 600, its own
  supervisor worker), and the reconciler fails a recording whose copy-in it has re-queued 6 times.
- **Playback** never uses a provider link: `POST /recordings/{id}/play` answers a signed link (5 minutes, bound to the
  person) to `GET /recordings/{id}/stream`, which also needs the session and re-runs `EnsureUserCanPlaySessionRecordingAction`
  on every (Range) request, and streams our copy as `audio/mp4`, inline, `Cache-Control: private, no-store`, `nosniff`.
- **To check in SCRUM-317:** item 7 below (does Daily's `cloud-audio-only` `.m4a` play inline with Range in Safari,
  Chrome and Firefox -- our stream now serves it), and whether Daily's access-link download of a 90-minute file finishes
  inside the copy-in's 540-second download timeout (`CopyInSessionRecordingAction::DOWNLOAD_TIMEOUT_SECONDS`, under the
  job's 600 s and the `recordings` connection's 900-second `retry_after`), and which host Daily's access link (and any
  redirect) uses -- narrow `RECORDING_DOWNLOAD_HOSTS` to it.
- **TT-3.4h:** if a provider writes straight to our bucket (`RecordingArtifact::onDisk`), allow-list the disks an artifact
  may name before turning it on; ranged reads from S3 (today the stream reads and skips up to a Range's start on a
  non-seekable stream) and a concurrency cap on the stream route are deferred there too (SCRUM-493 review R8/L3).

## Open items for SCRUM-317 (live verification)

Added to `documentation/operations/video-real-provider-checklist.md` ("Daily: session recording") in TT-3.4g
(SCRUM-494), with the copy-in checks from the SCRUM-493 section above; tick them there.

1. With room `enable_recording: "cloud-audio-only"` and a token `is_owner: false`,
   `permissions.canAdmin: false`, call `startRecording()` from the browser console. Does it start?
   (Decides whether the room window is a real exposure.)
2. With **no** `enable_recording` on room or token, does `POST /rooms/:name/recordings/start`
   with `type: cloud-audio-only` work?
3. Does update-room with `enable_recording: null` clear the property (check with
   `GET /rooms/:name`)? Does clearing it stop a running recording? (It shouldn't need to.)
4. Does REST `/recordings/stop` accept `{"instanceId": ...}`, and does it stop a recording started
   with a custom `instanceId`?
5. What does `recording.started.started_by` hold for a REST start? Does the payload include
   `room_name` despite the docs?
6. Webhook signature: compute HMAC over `X-Webhook-Timestamp + "." + rawBody` and confirm it
   matches; note the timestamp's unit (seconds or ms).
7. `cloud-audio-only` output: container/codec/bitrate of the `.m4a`, and whether it plays inline
   in Safari, Chrome and Firefox with HTTP Range.
8. `DELETE /recordings/:id`: afterwards, does the access link stop working and does
   `GET /recordings/:id` return 404?
9. Ask Daily support: default retention of recordings in Daily storage, and whether the Healthcare
   add-on's price and terms match the pricing page.
10. (SCRUM-490) Do `GET /recordings` items, or `GET /recordings/:id`, carry the `instanceId` we sent, and the
    recording `type`? Without an instance id the reconciler matches a recording to ours only by start time (within 30 s
    before / 2 min after our start was sent) and leaves two candidates alone (see the SCRUM-490 decision-log entry).
11. (SCRUM-490) Is the `GET /recordings` list newest first, and does `starting_after=<id>` give the next (older) page?
    (The reconciler doesn't rely on the order -- it reads to its 10-page cap and warns when items are out of order --
    but its completeness does rely on the paging.)
12. (SCRUM-490) Does `DELETE /recordings/:id` refuse a recording still `in-progress`? (The reconciler stops a running
    unknown recording first and deletes it on a later run.)
13. (SCRUM-490) Item 3 again, as a gate: does update-room with `enable_recording: null` clear it, as read back by
    `GET /rooms/:name` (`config.enable_recording`)? Does Daily report the cleared value as absent, `null` or `false`?
    (The read-back treats all three, and `""`, as cleared.) `RECORDING_DAILY_ROOM_ENABLE_FOR_START` stays off until
    it does.
14. (SCRUM-492) With a recording started through the REST API, do daily-js's `recording-started` and
    `recording-stopped` (and `recording-error`) events reach **every** participant -- including someone who joins or
    rejoins while it is already running (is `recording-started` sent to them on join, or is there a call state to
    read)? The call panel's indicator shows "Recording" if either our server or these events say so
    (`DailyVideoClient.js` `onRecordingChanged`); if the events don't reach re-joiners, the server status still covers
    them, but record it here.
