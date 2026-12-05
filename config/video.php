<?php

use App\Support\VideoRoomPrefix;

return [

    // TT-3.1a/SCRUM-274: which VideoProviderInterface adapter is active for this deployment --
    // a deployment-level choice, not a live per-session runtime switch (user's own explicit
    // decision, 2026-09-11: see documentation/decision-log.md). Only one of 'daily'/'chime' is
    // ever bound in the container at a time (see App\Providers\VideoServiceProvider).
    // SCRUM-458: 'fake' (App\Services\Fake\FakeVideoProvider) is for local/testing only -- it
    // throws when resolved in any other environment.
    'provider' => env('VIDEO_PROVIDER', 'daily'),

    // SCRUM-490 (review): every Daily room this deployment creates starts with this, so rooms (and their recordings)
    // from another environment on the same Daily domain can never be taken for ours -- the recording reconciler
    // ignores any room without it. VIDEO_ROOM_PREFIX if set (recommended in production), else the app's name,
    // environment and APP_URL host (e.g. "talktherapy-production-talktherapy-com-"); slugged, ending in "-", at most
    // 40 characters (App\Support\VideoRoomPrefix). Changing it only affects new rooms; rooms already created keep their
    // stored name. The rule stays one Daily domain and API key per environment
    // (documentation/operations/session-recording-providers.md); this is the backstop.
    'room_prefix' => VideoRoomPrefix::from(env('VIDEO_ROOM_PREFIX'), env('APP_NAME'), env('APP_ENV'), env('APP_URL')),

    // TT-3.2f-h/SCRUM-325: seconds a granted speaking permission may go without an activity ping
    // from the member's client before the scheduled sweep reverts them to receive-only. A client
    // that stops pinging can only ever LOSE permission -- never gain any -- since the publish
    // capability itself is enforced provider-side.
    // Floored at 30s so a blank/zero env value can't revoke every open grant on the next sweep.
    'speaking_grant_idle_timeout' => max(30, (int) env('VIDEO_SPEAKING_GRANT_IDLE_TIMEOUT', 300)),

    // SCRUM-378: how long a join, or a removal retry, waits for the same person's other one to
    // finish (App\Support\VideoJoinLock). Not an env setting: tests set it to 0.
    'join_lock_wait_seconds' => 10,

    // SCRUM-29 (TT-3.4): session recording, audio only, 1:1 adult sessions only (EnsureRecordingIsAllowedForSessionAction).
    // Changing any of these is a config change with its reasoning logged in documentation/decision-log.md.
    'recording' => [
        // Off until SCRUM-364's legal review covers the recording wording (the user's decision). Never read directly:
        // App\Support\SessionRecordingFeature::isOn() also needs a supported provider and, outside local/testing,
        // private object storage and the webhook secret.
        'enabled' => filter_var(env('RECORDING_ENABLED', false), FILTER_VALIDATE_BOOL),

        // Days a recording is kept once available, then deleted. 1-365; anything else (blank, 0, a typo) is the
        // default, as EMAIL_STOP_RESTORE_DAYS, so a bad value never means "delete everything tomorrow".
        'retention_days' => ($recordingDays = (int) env('RECORDING_RETENTION_DAYS', 30)) >= 1 && $recordingDays <= 365 ? $recordingDays : 30,

        // Who may play a recording: 'client' and/or 'counsellor' (comma-separated). Unknown values are dropped, so a
        // typo grants nobody anything; an empty list means nobody. Administrators are never a viewer here -- only
        // through the complaint-review unlock below.
        'viewers' => array_values(array_intersect(['client', 'counsellor'], array_map('trim', explode(',', (string) env('RECORDING_VIEWERS', 'client,counsellor'))))),

        // Whether an administrator reviewing a complaint may play the recording (logged as an admin content read).
        'admin_via_complaint_review' => filter_var(env('RECORDING_ADMIN_VIA_COMPLAINT_REVIEW', true), FILTER_VALIDATE_BOOL),

        // The version of the consent wording shown, stored with each answer. Not an env setting: new wording is a
        // code change, so its version changes with it.
        'consent_wording_version' => '2026-12-04',

        // The video providers recording works with. Chime is unsupported until the AWS decision (TT-3.4h).
        'supported_providers' => ['daily', 'fake'],

        // Daily's recording webhook secret (base64, from Daily's webhook setup), for verifying its HMAC signature.
        // Outside local/testing, recording on Daily stays off without it.
        'webhook_secret' => env('RECORDING_WEBHOOK_SECRET', ''),

        // SCRUM-491 (TT-3.4d): how long a request to record stays open for both people's answers, in seconds. A
        // request nobody (or only one person) agreed to becomes not_recorded when this runs out -- a decline is never
        // sent, so declining and not answering end the same way at the same time. 30-600; anything else (blank, 0, a
        // typo) is the default of 120.
        'consent_window_seconds' => ($recordingWindow = (int) env('RECORDING_CONSENT_WINDOW_SECONDS', 120)) >= 30 && $recordingWindow <= 600 ? $recordingWindow : 120,

        // SCRUM-491 (the user's decision): when a therapy is deleted while a session of it has an open complaint
        // (App\Support\RecordingComplaintHold), that session's recordings are kept for at most this many days from the
        // deletion -- and not deleted while the complaint stays open. 1-30; anything else is the default of 7.
        'deleted_therapy_retention_days' => ($recordingDeletedTherapyDays = (int) env('RECORDING_DELETED_THERAPY_RETENTION_DAYS', 7)) >= 1 && $recordingDeletedTherapyDays <= 30 ? $recordingDeletedTherapyDays : 7,

        // SCRUM-491 (security review M3, the user's decision): the longest an open complaint may keep a recording past the
        // moment it was due to be deleted (App\Support\RecordingComplaintHold); after that it goes even while the
        // complaint is open. 1-365; anything else is the default of 90.
        'complaint_hold_max_days' => ($recordingHoldDays = (int) env('RECORDING_COMPLAINT_HOLD_MAX_DAYS', 90)) >= 1 && $recordingHoldDays <= 365 ? $recordingHoldDays : 90,

        // SCRUM-491 (review): how many times the counsellor may ask to record in one session (every request counts,
        // whatever became of it), so a client who doesn't agree isn't asked over and over. 1-10; anything else is the
        // default of 3. After a request runs out unanswered, the next ask also waits one consent window.
        'max_asks_per_session' => ($recordingAsks = (int) env('RECORDING_MAX_ASKS_PER_SESSION', 3)) >= 1 && $recordingAsks <= 10 ? $recordingAsks : 3,

        // SCRUM-490 (TT-3.4c): the longest a recording may run, sent with every provider start (Daily's own default is
        // about four hours). 900-10800 seconds; anything else (blank, 0, a typo) is the default of 90 minutes.
        'max_duration_seconds' => ($recordingMax = (int) env('RECORDING_MAX_DURATION_SECONDS', 5400)) >= 900 && $recordingMax <= 10800 ? $recordingMax : 5400,

        // SCRUM-490: whether Daily's REST start needs the room's enable_recording. Unknown until SCRUM-317's live test
        // (the SCRUM-488 spike), so off: the room never gets it. If the live test shows the start needs it, turning this
        // on sets it on the room just before the server's start and clears it (null) straight after. Never on a token.
        'daily_room_enable_for_start' => filter_var(env('RECORDING_DAILY_ROOM_ENABLE_FOR_START', false), FILTER_VALIDATE_BOOL),

        // SCRUM-490: ReconcileSessionRecordingsAction. A recording that hasn't moved for this many minutes is checked
        // with its provider; provider recordings this many hours old or newer are matched against ours. Not env
        // settings.
        'reconcile_after_minutes' => 10,
        'reconcile_lookback_hours' => 24,

        // SCRUM-490 (review): the reconciler's kill switch (RECORDING_RECONCILE_ENABLED, default on) -- for an incident
        // where it is doing something wrong at the provider. Off, nothing settles stuck recordings or deletes provider
        // copies, so turn it back on once the cause is fixed.
        'reconcile_enabled' => filter_var(env('RECORDING_RECONCILE_ENABLED', true), FILTER_VALIDATE_BOOL),

        // At most this many provider calls per reconciler run (a run also stops at the provider's first 429).
        'reconcile_max_provider_calls' => 100,

        // SCRUM-493 (review L2): the hosts a recording's download link (Daily's access link) may point at -- each one
        // or any subdomain of it, https only, redirects included (comma-separated). Security re-review N2: Daily's own
        // domain only by default -- if its links (or their redirects) go to an S3 bucket, that exact bucket host is added
        // once SCRUM-317 has seen it, never all of amazonaws.com. Never empty in production: nothing could be copied in.
        'download_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('RECORDING_DOWNLOAD_HOSTS', 'daily.co'))))),
    ],

];
