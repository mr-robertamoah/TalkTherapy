# Monitoring: guardian pauses, safeguarding exceptions and live calls

What to watch in the logs and the scheduler for the guardian-pause work (SCRUM-288, 381, 382) and
group leaving (SCRUM-73). Logs go to Laravel's default channel (`storage/logs/laravel*.log` in
Docker). The context in each line is ids only, never names or reasons.

## Lines to alert on

| Level | Message (starts with) | Where | What it means | What to do |
|---|---|---|---|---|
| error | `Could not end an expired safeguarding exception.` | `SafeguardingExceptionService::endExpiredExceptions()` | One exception's end couldn't be recorded (context: `exception`, `error`). The exception has **still stopped applying**, because enforcement reads `ends_at`. But the minor wasn't taken out of calls or told about the new pause. | The next minute's sweep retries it on its own. Alert if the same `exception` id keeps coming back. |
| error | `The safeguarding exception expiry sweep failed.` | `routes/console.php` (`end-expired-safeguarding-exceptions`, `onFailure`) | The whole sweep failed (for example, the database was unreachable). | Alert on more than a few in a row. It runs every minute, so one blip heals itself. |
| error | `The automatic session end confirmation sweep failed.` | `routes/console.php` (`auto-confirm-session-ends`, `onFailure`) | The hourly SCRUM-558 sweep failed as a whole. Sessions waiting for their end are neither confirmed nor reminded. | Check the database and the exception report. Alert on two in a row. |
| error | `A session end could not be confirmed automatically.` | `AutoConfirmSessionEndsAction` | One session (context: `session_id`) failed. The rest of the run carried on, and the next run tries it again. | If the same `session_id` repeats, look at the reported exception, then confirm, review or close that session by hand. |
| critical | `Nobody could be told of a session end waiting for review` | `NotifyUninvolvedAdminsAction` (from `SendSessionEndToReviewAction`) | Every administrator is involved in the session (or there are none). The support address was emailed if one is set. | Make sure an uninvolved administrator exists and checks the review. |
| error | `Session end review notes not pruned: SESSION_END_REVIEW_NOTE_RETENTION_DAYS must be a number of at least 30 days.` | `PruneSessionEndReviewNotesAction` (daily 03:25, SCRUM-558 M5) | The nightly clear of closed reviews' words was skipped: the setting isn't a number, or is under 30 (context: `configured`). Nothing was cleared. | Fix `SESSION_END_REVIEW_NOTE_RETENTION_DAYS`. Alert on any one: it runs once a day. |
| error | `The session end review note prune failed.` | `routes/console.php` (`prune-session-end-review-notes`, `onFailure`) | The clear threw partway through. Batches already cleared stay cleared; the rest go the next night. | Look at the exception. Try it with `php artisan schedule:test --name=prune-session-end-review-notes`. |
| info | `Automatic session end confirmation is back on: waiting sessions got a fresh window.` | `AutoConfirmSessionEndsAction` (first run after `SESSION_END_AUTO_CONFIRM_ENABLED` is back on) | Context: `paused_since` (when a run first saw it off), `sessions` (how many) and `session_ids`. Each of those got a fresh 72-hour window; their earlier `end_requested_at` was overwritten, so this line is its only record. | No action. Keep the line: it is how to tell why a session's deadline moved. If the switch was off for less than an hour, or the scheduler was down meanwhile, no run saw it off and this line never comes -- lapsed sessions were confirmed on the next run instead. |
| (query) | Open session end reviews older than 3 days: `SELECT COUNT(*) FROM session_end_reviews WHERE status = 'open' AND created_at < UTC_TIMESTAMP() - INTERVAL 3 DAY;` | -- | Sessions whose end waits for an administrator's decision, not yet billed or closed. | Alert when above 0. Decide them in the admin area (SCRUM-558 M5). |
| warning | `Could not take a person out of a live call yet; retrying from the queue.` | `RemovePersonFromLiveCallsAction` | The first try failed or the join lock was busy. A `RemovePersonFromLiveCallJob` was queued. | No action. Watch the rate. |
| error | `Could not take a person out of a live call; they may still be in it.` | `RemovePersonFromLiveCallJob::failed()` | Every retry failed (context: `session_id`, `person`, `reason`, `exception`). **The person may still be in the call.** | Page someone. End the session's call by hand if it is still live. |
| error | `Could not finish pausing a minor's therapies for a missing guardian.` | `HandleGuardianLossJob::failed()` | The queued loss handling threw (context: `ward`, `trigger`). The pause itself is in force, because the gate is live. But the minor or their counsellors may not have been told, or taken out of calls. | Look at the error, then re-run the handling for that ward if needed. The job has `tries = 1` on purpose: a retry could tell people twice. |
| warning | `A best-effort step failed.` | `App\Support\BestEffort` | A side step (a notice, a broadcast, a live-call removal) failed, and the rest went ahead. `step` says which one, for example `guardian-access-notify`, `client-access-notify`, `continuation-counsellor-notify`, or one of the group steps below. | Alert on a spike, or on a step that fails every time. |
| error | `Notifications not pruned: NOTIFICATIONS_RETENTION_DAYS must be a number of at least 7 days.` | `PruneNotificationsAction` (daily 02:30, SCRUM-39) | The nightly notification prune was skipped because the setting is missing a number, or under 7 (context: `configured`). Nothing was deleted. | Fix `NOTIFICATIONS_RETENTION_DAYS`. Alert on any one: it runs once a day. Setting it to 1–6 on purpose is how to pause pruning without a deploy. |
| error | `The notification retention sweep failed.` | `routes/console.php` (`prune-notifications`, `onFailure`) | The prune threw partway through. Batches already deleted stay deleted; the rest go the next night. | Look at the exception. Try it with `php artisan schedule:test --name=prune-notifications`. |
| error | `Support messages not pruned: CONTACT_MESSAGE_RETENTION_DAYS must be a number of at least 30 days.` | `PruneContactMessagesAction` (daily 03:15, SCRUM-584) | The nightly prune of handled support messages was skipped because the setting is missing a number, or under 30 (context: `configured`). Nothing was deleted. | Fix `CONTACT_MESSAGE_RETENTION_DAYS`. Alert on any one: it runs once a day. Setting it to 1–29 on purpose is how to pause pruning without a deploy. |
| error | `The support message retention sweep failed.` | `routes/console.php` (`prune-contact-messages`, `onFailure`) | The prune threw partway through. Batches already deleted stay deleted; the rest go the next night. | Look at the exception. Try it with `php artisan schedule:test --name=prune-contact-messages`. |
| error | `The failed jobs prune failed.` | `routes/console.php` (`prune-failed-jobs`, `onFailure`, SCRUM-584) | `queue:prune-failed --hours=720` threw. Failed jobs older than 30 days (whose payloads can hold guests' email addresses) are being kept. | Look at the exception. Try it with `php artisan schedule:test --name=prune-failed-jobs`. Note that a `failed_jobs` row is kept 30 days, so look into failures within that time. |
| warning | `Registration refused: too many accounts from one address.` | `RegisteredUserController::store` (SCRUM-400) | One network address (`address`: a keyed hash, never the address) created `REGISTRATIONS_PER_HOUR_PER_ADDRESS` accounts in the last hour. | Many with the **same** `address` across unrelated sign-ups usually means `TRUSTED_PROXIES` isn't set behind the proxy, so everyone looks like one address. Fix that at once. Otherwise, a burst is likely abuse; raise the limit only if real people (carrier NAT) are being refused. |
| info | `Contact us honeypot filled; message not stored.` | `SupportMessageController::store` (SCRUM-580, SCRUM-588) | The hidden "Contact us" field was filled, so the message was answered like a sent one and not kept. Context: `address` (a keyed hash of the network address, the same `ClientAddress` key as the registration limiter, never the address), `type`, `signed_in`. Never the words. | No action for a trickle. Many from one `address` is a bot. A `signed_in: true` line now and then is likely a browser autofilling the field: if one person reports a message that never arrived, look for it here. |
| warning | `TRUSTED_PROXIES entries ignored.` | `AppServiceProvider::boot` (SCRUM-138) | At boot: entries in `TRUSTED_PROXIES` that would trust more than a proxy (`ignored`: a wildcard, `REMOTE_ADDR`, `PRIVATE_SUBNETS`, a range wider than /8 or /29, an IPv4-mapped IPv6 range, or a typo) were dropped. | Fix the env value now: if the proxy's real address was among them, every visitor looks like the proxy (one sign-up limit, one urgent-help limit, http). |
| warning | `Urgent help push not delivered to some devices.` | `SendHelpPushJob` (SCRUM-399) | Some devices couldn't be reached for a ring or its withdrawal (context: `helpRequest`, `kind`, `failed` count -- never an endpoint). Devices the push service says are gone are deleted on their own. | A steady stream means the VAPID keys changed, or the queue can't reach the push services. The in-app ring and the administrators' alerts still work. |
| alert | a `failed_jobs` row for `App\Jobs\SendHelpPushJob`, or the oldest `jobs` row with `queue = 'urgent'` older than about 60s | the queue (SCRUM-399) | A push job ran out of retries, or nothing is working the `urgent` queue (a worker started without `--queue=urgent,default`). | Check the worker's command line and `failed_jobs.exception`. A `DecryptException` means `APP_KEY` changed without `APP_PREVIOUS_KEYS`. |
| error | `The urgent help sweep failed.` | `routes/console.php` (`sweep-help-requests`, `onFailure`, SCRUM-395) | The every-minute urgent help sweep threw: waiting requests aren't expiring, ended chats aren't closing, and the backstop alerts to administrators aren't going out. | Alert on two or more in a row. `GET /api/health/scheduler` also turns 503 with `helpRequestsOverdue: true` once a request has waited past its expiry plus two minutes. |
| warning | `Urgent help ring skipped: the platform-wide ring cap was reached.` | `RingAvailableCounsellorsAction` (SCRUM-395) | More than `HELP_RINGS_PER_MINUTE` requests from one bucket (`bucket`: `established`, or `new` for new or unverified accounts) asked in one minute; this one (`helpRequest`) wasn't rung. It is still waiting, marked "Not rung" at the top of the admin queue, and administrators were alerted at once; "Ring again" rings it. | A burst in `new` is likely abuse: look at the admin help queue. In `established`: an incident, or the cap is too low for real traffic. To stop all new requests, see "The urgent help kill switch" below. The counter is per cache store (the file store counts loosely under heavy bursts and per host). |

The group steps (SCRUM-73/383), each logged with `group_therapy_id` and `user_id`:

| `step` | What failed | Effect |
|---|---|---|
| `group-leave-live-calls` | Taking the leaver out of the group's live call (it retries from the queue itself, see below). | They may stay in a running call for a while. |
| `group-leave-notify-team` | "A member left your group" to the creator and active counsellors. | Nobody on the team is told. |
| `group-leave-notify-guardians` | "Your ward left" to a minor's guardians. | The guardians aren't told. |
| `group-leave-notify-safeguarding-requester` | "Your request was closed" to a counsellor whose safeguarding exception request for the leaver was closed (also `request`). | The request is still closed; they just aren't told. |
| `group-leave-broadcast-leaver` | `GroupTherapyLeftEvent` to the leaver's other open pages. | Their other tabs stay on the group until reloaded. |
| `group-leave-broadcast-group` | `GroupTherapyMembershipChangedEvent` to the group's open pages. | Other members' pages show the old member count until reloaded. |
| `group-join-notify-guardians` | "Your ward joined" to a minor's guardians, for any way of joining. | The guardians aren't told. |
| `group-join-broadcast-group` | `GroupTherapyMembershipChangedEvent` after a join. | Other members' pages don't refresh until reloaded. |
| `group-membership-request-broadcast-creator` (SCRUM-386) | `GroupTherapyMembershipRequestReceivedEvent` to the group's creator (a counsellor-created group's counsellor user) after someone asks to join (also `request`). The event is queued, so delivery also needs the queue worker. | The creator's open group page and Requests pop-up don't show the request until reloaded; the request itself is saved. |

One more step, outside the groups (SCRUM-387), logged with `request`:

| `step` | What failed | Effect |
|---|---|---|
| `admin-todo-cache-forget` | Clearing the admin overview's cached counts after an admin queue request was created or changed status (`Request::booted()`, `Request::adminQueueChanged()`). | The request is saved or answered as normal; the overview and sidebar badges can show the old counts for up to a minute. |

Counsellor verification (SCRUM-31), logged with `counsellor`:

| `step` | What failed | Effect |
|---|---|---|
| `counsellor-verification-reminder` | Queueing the "your verification ends soon" notice. | The reminder is recorded as sent but the counsellor isn't told; the 7-day one still goes. |
| `counsellor-verification-reminder-admin` | Queueing the notice to the administrator who last accepted them. | That administrator isn't told; the overview's renewals count still shows them. |
| `counsellor-verification-ended` | Queueing the "your verification has ended" notice. | The end is recorded; the counsellor isn't told (it applies anyway). |
| `counsellor-verification-revoked` | Queueing the revocation notice with its reason. | The revocation stands; the counsellor isn't told why. |

The daily sweeps (05:00 and 05:15 UTC) log `The counsellor verification reminder sweep failed.` and
`The ended counsellor verification sweep failed.` -- alert on either, since each runs once a day.
One counsellor failing logs `A counsellor verification reminder failed.` or `Recording an ended
counsellor verification failed.` (with `counsellor`) and the rest carry on. Run one on demand with
`docker compose exec -u www-data php php artisan schedule:test --name=counsellor-verification-reminders`.
A verification stops counting the moment it ends whatever the sweep does; the ended sweep looks back
30 days, so a longer scheduler outage loses only those records and notices.

Counsellors verified before SCRUM-31 shipped get end dates spread from release + 12 months to
release + 12 months + 60 days (one per counsellor, fixed by id -- SCRUM-389), so reminders and ends
trickle in over about two months. Watch the overview's renewals count from about 30 days before
release + 12 months until about two months after.

Preference ranking (SCRUM-113) runs SQL on every Home and Public list request. If one of those
queries fails, Laravel's exception report includes its bindings -- the viewer's own preference ids
(cases, languages, religions). Treat those logs as personal data.

Related lines worth a dashboard but not a page: `Could not send a safeguarding exception reminder.`,
`The safeguarding exception reminder sweep failed.` (hourly) and `Could not queue the announcement
of an existing pause.` (backfill, below).

## Info keys (for dashboards and audits)

- `guardian_access.paused`: a minor's therapies were paused. Context: `ward`, `trigger`,
  `therapies`, `groups`, `video_rooms_left`.
- `guardian_access.resumed`: a minor's therapies started again. Context: `ward`, `trigger`,
  `therapies`, `groups`.
- `guardian_access.resume_not_announced`: the pause lifted, but nothing could carry on (everything
  else was still blocked, or nothing was open), so nobody was told.
- `guardian_access.existing_pauses_announced`: the backfill queued these wards (`wards`).
- `safeguarding_exception.granted` / `safeguarding_exception.ended`: who granted or ended which
  exception (`exception`, `ward`, `by`, plus `request`/`renews` on a grant).
- `group_therapy.member_left` (SCRUM-73): a member left a group. Context: `group_therapy_id`,
  `user_id`.
- `Two-factor sign-in reset requested by an administrator` (SCRUM-34c/424, notice): a super administrator scheduled a
  reset (lost phone and recovery codes). Context: `admin_id`, `user_id`, `reset_id`, `due_at`, `ip` -- ids only. Each
  should match a support request that confirmed who the person was; a burst, or an unexpected `admin_id`, may mean a
  taken-over super-admin account or someone talking support into resets.
- `Two-factor sign-in reset requested on the server` (SCRUM-34d/424, notice): `user:two-factor-reset` scheduled one.
  Context: `user_id`, `admin`, `by` (the sudo user, else the process owner -- often just `www-data`, so match it to
  the SSM history for that time), `host`, `forced`, `reset_id`, `due_at`.
- `Two-factor sign-in reset on the server` (SCRUM-34d/424, notice): `--now` -- applied at once, no wait. Context as
  above plus `immediate: true`, `has_reason`. Rare by design: every one should be a documented break-glass. Alert on
  any; one with `admin: true` that nobody can account for means the server access itself needs looking at.
- `Two-factor sign-in reset applied` (SCRUM-424, notice): the wait ended and it applied. Context: `reset_id`,
  `user_id`, `requested_by`, `source`.
- `Two-factor sign-in reset cancelled` / `… cancelled on the server` (SCRUM-424, notice): stopped before applying;
  `reason` is `link`, `signed_in`, `profile`, `self_change`, `admin`, `server`, `superseded` (set up again meanwhile) or
  `already_off`. A cancel by the person (`link`, `signed_in`, `profile`) may mean the reset wasn't wanted -- check
  the request behind it.
- The `two_factor_resets` table is the durable record of resets (who asked, the reason, when due, how it ended).
- `TWO_FACTOR_ADMINS_REQUIRED_FROM is not a date (YYYY-MM-DD); …` (SCRUM-34d, warning, at most once per request): the
  configured date couldn't be read, so two-factor is **not** required for administrators. Context: `value`. Fix the
  `.env` and `php artisan config:clear`. Alert on any occurrence -- a requirement you think is on isn't.
- `Notifications pruned.` (SCRUM-39, daily): what the notification prune deleted for good. Context:
  `deletedByDays` (count per retention period in use), `ownerless` (notifications of owners deleted
  for good), `defaultDays`. A sudden jump usually means the default was lowered.

A sudden jump in `guardian_access.paused` usually means guardianships were removed in bulk, or many
dates of birth were changed. Check it against the admin log.

## The live-call retry

`RemovePersonFromLiveCallJob`: `tries = 4`, `backoff = [10, 30, 90]` seconds, so it gives up about
2 minutes 10 seconds after the first failure. Each run re-checks under the person's video join
lock, by the same policy (guardian loss, suspension, or no longer a member), so a retry never
removes someone who was let back in the meantime. Only the final failure logs an error (above). A
growing `failed_jobs` count for this class means video removal is broken.

## The every-minute sweep

`end-expired-safeguarding-exceptions` runs every minute (`withoutOverlapping(10)`) from the `queue`
container's `schedule:work`. It only does the side effects. An exception stops applying at
`ends_at` even if the sweep is down. So a stopped scheduler means no "paused again" notices and no
live-call removal, but never a minor who keeps writing past the end.

- Watch the scheduler as a whole through `GET /api/health/scheduler`. It returns 503 when the
  heartbeat is older than 5 minutes (SCRUM-373).
- `safeguarding-exception-expiry-reminders` runs hourly (`withoutOverlapping(30)`).
- Check by hand:
  `docker compose exec -u www-data php php artisan schedule:test --name=end-expired-safeguarding-exceptions`.

## Running the backfill (once, after deploying SCRUM-382)

```bash
docker compose exec -u www-data php php artisan guardians:announce-existing-pauses --dry-run
docker compose exec -u www-data php php artisan guardians:announce-existing-pauses
```

- **Always run it as `www-data`** (in production, the web server's user), never root. It writes a
  marker for each account to the scheduler's cache store, and files root creates under `storage/`
  can't be written by the app afterwards (see CLAUDE.md).
- It exits with 1, and lists the accounts it couldn't queue, when queueing fails for any of them.
  Running it again retries just those accounts, because the others keep their markers.
- The work itself runs on the queue (`HandleGuardianLossJob`), so the worker must be up and running
  the new code: run `docker compose restart queue` after deploying.

## After deploying SCRUM-73/383

- **Restart the queue** (`docker compose restart queue`): a running worker has the old code in
  memory and doesn't know the `no_longer_member` removal reason of `RemovePersonFromLiveCallJob`, so
  a leaver's retried live-call removal would fail until it restarts.
- `GroupTherapyMembershipRequestAcceptedGuardianNotification` is now
  `GroupTherapyMemberJoinedGuardianNotification`. A notice of the old class still waiting in the
  queue at deploy fails to unserialise; drain the queue first if any can be pending.

## Closed accounts and stored notices (WardRef)

Anonymising a closed account (`AnonymiseClosedAccountAction`) replaces the person's name in other
people's stored notices that carry their `wardRef` (an HMAC of their id with `APP_KEY`): the pause,
resume and continuation notices, and "a member left your group".

- **Rotating `APP_KEY`:** keep the old key in `APP_PREVIOUS_KEYS` for as long as notices written
  under it may still need renaming. Refs are matched under the current key and every previous one;
  once a key is dropped from that list, notices written under it keep the name.
- **The lookup (SCRUM-386):** the ref is also an indexed generated column, `notifications.ward_ref`
  (stored on MySQL, virtual on SQLite), so these rows are found by an index lookup on it -- no
  LIKE over `data`, no table scan. It is a plain non-locking read, and each match is updated by its
  primary key. A row whose `data` isn't valid JSON, or has no ref (or a JSON null one), has a null
  `ward_ref` and is never matched. Adding the column rebuilt the `notifications` table on MySQL
  (deploy it in a quiet window). Neither the column nor `data.wardRef` is ever serialised
  (`App\Models\DatabaseNotification`).

## Admin overview caching (SCRUM-387)

The admin overview's to-do counts and the sidebar badges (`GetAdminToDoCountsAction`, the badges
through `GET /administrator/badges`) are cached in the app's default cache store:

| Key | What | TTL |
|---|---|---|
| `admin-todo:generation` | A random generation in every key below except the paused-minors one. Moving it on (`GetAdminToDoCountsAction::forget()`) is how they are cleared: whenever an admin queue request is created or changes status. | forever |
| `admin-todo:{generation}:shared` | The counts every administrator sees, worked out without a viewer. | 60 s |
| `admin-todo:{generation}:super` | Super administrators' safeguarding total, "no longer needed" and failed jobs. | 60 s |
| `admin-todo:{generation}:user:{id}` | One super administrator's safeguarding split (can answer / involved). | 60 s |
| `admin-todo:paused-minors` | Paused minors with an open therapy and no exception -- the expensive one, on the overview only. Outside the generation: answering a request doesn't change it. | 5 min |
| `admin-platform-stats` | The platform stats (`GetPlatformStatsAction`), shown with an "as of" time. Not cleared by answers. | 15 min |

- `php artisan cache:clear` (as `www-data`) resets all of them; the next overview works them out
  again.
- An old generation's keys aren't deleted, they just expire.
- The cache is the single node's file store in Docker. With more than one app node, the store must
  be shared (Redis, database) for a clear on one node to reach the others.

## Websocket subscriptions after leaving

The websocket server doesn't re-authorise a subscription a member already holds, so a leaver's open
pages could stay on the group's presence channel (its roster and broadcasts) until they reconnect.
Nothing closes that subscription server-side: Reverb v1.10's terminate-connections API
(`UsersTerminateController`) reads `user_id` from every connection's first channel and answers 500
when that is a private channel (as `private-users.{id}` always is in this app). A leave run against
the live stack with an open subscription logged `group-leave-terminate-presence ... Internal server
error.` and left the connection open, so the call was removed (as for suspensions, SCRUM-366).

What keeps a leaver off the group: their leaving page and `GroupTherapyLeftEvent` take every open
page of theirs off the group and release the channel, and every later subscription is refused
(`routes/channels.php` checks `isParticipant()`). **Residual risk:** a deliberately modified client
keeps its existing subscription until it disconnects, and so keeps seeing the presence roster
(broadcast keys and display names) and the group's broadcasts. Those carry ids only (session ids,
payload-less membership/access changes), never message content; everything they point to is
fetched through the API, which refuses a former member. The same holds for a session chat channel
(`sessions.{id}`) they already had open, which does carry messages: a modified client that ignores
`GroupTherapyLeftEvent` keeps receiving that session's new messages until it disconnects. Closing
these server-side waits on a Reverb terminate API that works with private channels (SCRUM-366).

## Urgent help: the health check and the kill switch (SCRUM-395)

- `GET /api/health/scheduler` also returns 503, with `helpRequestsOverdue: true`, when an urgent help request
  has been waiting past `HELP_EXPIRE_AFTER_MINUTES` plus two minutes: the minute sweep that expires them has
  stopped or is failing. One stuck request is enough, even with the heartbeat fine. It says only yes or no,
  never which request.
- **The kill switch.** To stop new urgent help requests (requests already made carry on, and the dialog still
  shows the emergency numbers): set `HELP_ENABLED=false` in `.env.docker` (or the server's env), then
  `docker compose up -d --force-recreate php queue` -- containers read their env file only when they are
  created, so `config:clear` alone changes nothing. If config is cached, run `php artisan config:cache` after.
  Back on: `HELP_ENABLED=true` and the same.


## Email changes (SCRUM-422, SCRUM-425)

- `EmailChangedNotification` in `failed_jobs`: the warning to an account's previous address didn't go out -- sent when
  someone changes their own email (SCRUM-422) and when a super administrator changes it (SCRUM-425), only when the old
  address was verified. It's the only email the real owner gets if someone else changed it -- check the mail settings
  and retry (`php artisan queue:retry`). It needs a running queue worker (`default` queue).
- `Account email change requested by an administrator` (SCRUM-425/427, notice): a super administrator asked for a new
  sign-in email on someone's account from the admin user edit. Context: `admin_id`, `user_id` -- ids only. It only
  takes effect once the new address's owner confirms it. Each should match a support ticket.
- `Account email change requested` (SCRUM-427, notice): the person asked for a new email on their profile (password
  given). `Account email change confirmed, waiting` (notice): its owner confirmed it; it takes effect after
  `EMAIL_CHANGE_WAIT_HOURS` (48). `Account email change applied` (notice; `requested_by_team`): it's now the
  account's -- after a change the team asked for, the person's other sessions end. `Account email change cancelled`
  (notice): dropped from the profile.
- `Account email change stopped by its owner` (SCRUM-427, **warning**): someone pressed "This wasn't me" in the warning
  to the account's current address -- the change was dropped and every session ended. Likely an account under attack:
  look at who asked (the request's log line) and help the person secure the account. `two_factor_during_wait` true
  (SCRUM-428/431): two-factor was turned on during the change or in the `EMAIL_STOP_TWO_FACTOR_LOOKBACK_DAYS` (14)
  before it, so a cancellable two-factor reset was scheduled and both addresses told. `email_restored` true
  (SCRUM-433): the account had no email, and its remembered address (remembered within `EMAIL_STOP_RESTORE_DAYS`, 30)
  was put back. **`has_email` false** (SCRUM-433): the account now has no email at all -- its remembered address was
  remembered too long ago, has no date (remembered before SCRUM-433), or belongs to another account -- so the owner
  can't use "Forgot your password?" and was told to contact support. Follow up on every one: confirm who they are as
  in `two-factor-reset-identity-check.md` before setting an address by hand.
- `Email change warning not sent: the remembered address is another account's` (SCRUM-431, notice; `user_id`): the
  account's last verified address now belongs to another account that verified it, so the change's warnings (with
  "This wasn't me") weren't sent there -- the change still waits. Rare; a burst suggests someone registering or
  taking over remembered addresses.
- `The email change sweep failed.` / `An email change could not be applied` (error): confirmed changes aren't taking
  effect (scheduler `apply-due-email-changes`). Late, never early.
- `ConfirmNewEmailNotification` in `failed_jobs` (SCRUM-427): the link to a new address didn't go out, so the change
  can't be confirmed -- it needs a running queue worker (`default`). Retry (`queue:retry`), or the person sends it
  again from their profile.
- `Account email marked verified by an administrator` (SCRUM-425, notice): a super administrator ticked an address
  verified by hand. Rare; check it was the person's own address.
## Data copy (SCRUM-432)

- `Data copy downloaded` (notice; `user_id`): the person's password (and two-factor code) passed and their copy started
  writing. It means started, not finished: an exception logged with the same request (`Data copy failed while
  writing`, error) means they got a cut-off file. At most 3 per account an hour (the throttle; 429s on the route are
  expected). A burst across accounts, or one soon after an `Account email change requested`, suggests a takeover.
- `DataCopyDownloadedNotification` in `failed_jobs`: the owner wasn't told of a download -- it needs the queue worker
  (`default`); retry with `queue:retry`.

## Journal export (SCRUM-38) and notification choices (SCRUM-40)

- `Journal exported` (notice; `user_id`, `entries`): the password (and two-factor code) passed and the PDF was made. At
  most 3 per account an hour (429s on `profile.journal.export` are expected). A burst across accounts, or one soon after
  an `Account email change requested`, suggests a takeover.
- `Maximum execution time`, `Allowed memory size` or a 504 on `POST /profile/journal/export`: an export outgrew the
  host's limits (production checklist); that person is held off for up to 2 minutes by the lock. Lower
  `JOURNAL_EXPORT_MAX_CHARACTERS` if it repeats.
- `JournalExportedNotification` in `failed_jobs`: the owner (or the address a recent email change replaced) wasn't told
  of an export -- it needs the `default` worker; `queue:retry`.
- `DecryptException` on `/profile/journal` or the data copy: `APP_KEY` changed without `APP_PREVIOUS_KEYS`.
- "I never got X": check `users.notification_channels` first (null means everything is sent; only what is off is
  stored). A switched-off notice is simply not sent -- no log line.

## Outcome check-ins (SCRUM-37) and encrypted notes (SCRUM-437)

- `Check-in answer needing attention arrived too late to be saved` (warning; `check_in_id`): a client gave a self-harm
  answer on a check-in that had expired, been withdrawn or whose therapy ended. The counsellor was still sent the
  attention notice -- alert on any and confirm it was delivered.
- `Check-in notice had no counsellor to go to` (warning; `check_in_id`, `notice`): with
  `notice = OutcomeCheckInAttentionNotification`, a self-harm answer reached no one -- follow up through support.
- `OutcomeCheckInAttentionNotification` in `failed_jobs` (queue `urgent`): the counsellor wasn't told an answer needs
  their attention -- `queue:retry` at once and check the worker.
- Daily: unacknowledged attention answers older than two days --
  `SELECT id, counsellor_id, completed_at FROM outcome_check_ins WHERE needs_attention = 1 AND attention_acknowledged_at IS NULL AND completed_at < NOW() - INTERVAL 48 HOUR;`
- 404s on `api.check_ins.*` mean `CHECK_INS_ENABLED` is off; 429s are the throttles or the per-counsellor daily cap.
- `DecryptException` on notes, check-ins or the data copy: `APP_KEY` changed without `APP_PREVIOUS_KEYS`, or
  `2026_12_05_100000` stopped partway (`migrate:status` shows it Pending).

## Signed-out tabs (SCRUM-423)

- `GET /session/check` answers 401 to an ended session by design -- leave it out of any 4xx-rate alert. A burst of
  429s there means a page checking far more often than it should.
- `SessionCheckRequestedEvent` rows in `failed_jobs` (or rescued exceptions) mean the nudge isn't reaching Reverb:
  open tabs then find out about an ended session only on their next request. Nothing is less secure (EndStaleSessions
  still refuses them).

## Two-factor reset wait (SCRUM-424)

- Resets apply only from the scheduler -- `GET /api/health/scheduler` going 503 covers it. Overdue ones directly:
  `php artisan tinker --execute='echo App\Models\TwoFactorReset::pending()->where("due_at","<",now()->subMinutes(5))->count();'`
  -- above 0 means the sweep isn't running, a row is stuck, or the warning email hasn't gone out.
- `Two-factor resets are due but the person has not been emailed yet; they wait` (warning, each minute while true):
  the warning email (`TwoFactorResetRequestedNotification`) hasn't gone out -- the queue worker or mail is down, or
  the job failed (`failed_jobs`; retry with `queue:retry`). Nothing applies until it has.
- `A two-factor reset could not be applied` (error; `reset_id`, `error`): one row threw; it's retried every minute.
  The same `reset_id` repeating means a stuck row -- look at it, or cancel it (`user:two-factor-reset <user> --cancel`).
- `The two-factor reset sweep failed.` (error): the whole sweep threw -- no reset is applying. Alert on two in a row.

## Session recording (SCRUM-490, SCRUM-491, SCRUM-493)

Recording is off by default (`RECORDING_ENABLED`), but `recordings:reconcile` runs every 5 minutes whenever the video
provider supports recording (see `production-checklist.md`). SCRUM-491: `RECORDING_RECONCILE_ENABLED=false` also switches off the
backstops for consent expiry and for withdrawal and therapy-deletion deletes (the queued jobs still run). A failing
`ExpireSessionRecordingRequestJob` logs nothing of its own -- it only shows in `failed_jobs` (and the reconciler's
`expired` count). Until recording is switched on in production, any of the
lines below other than the info lines is unexpected.

| Level | Message (starts with) | Where | What it means | What rate is a problem / what to do |
|---|---|---|---|---|
| critical | `A Daily room may still let participants start a recording: clearing enable_recording after a start could not be confirmed.` | `DailyRecordingProvider::start()` | Only with `RECORDING_DAILY_ROOM_ENABLE_FOR_START` on: the room kept `enable_recording` after the start (context: `room`, `session_recording_id`). Anyone in the call might start a recording from their browser. The reconciler re-secures the room every run. | Any occurrence: page. Check the room in Daily's dashboard; end the call if it can't be cleared. |
| critical | `A video room may still let participants start a recording: securing it failed.` | `ReconcileSessionRecordingsAction` (step 5) | The reconciler's re-clear of a room failed or didn't take (context: `video_session_id`). | Any occurrence: page, as above. |
| warning | `A provider recording we do not hold was stopped or deleted.` | `ReconcileSessionRecordingsAction` | A recording in one of this environment's own rooms (prefix and a video session in this database) that matches none of ours (context: `provider`, `providerRecordingId`, `room`, `inProgress`) -- someone started one we didn't, or a start's answer was lost. Stopped and deleted whether or not recording is on: nobody consented to it. | **Alert on any production occurrence**; investigate who started it (Daily's dashboard / `started_by`). |
| warning | `A provider recording can't be told apart from another; left for a later run.` | reconciler | Two of our starts in one room, or two unmatched recordings in one start's window, are too close to tell apart (once a day per recording; context: `providerRecordingId`, `room`). Recordings without a provider id in that run aren't judged. | More than one a day: look at the rows by hand. |
| warning | `A running provider recording in our room has no instance id, so it can't be stopped safely; it is deleted once it finishes.` | reconciler | A recording we don't hold is running in one of our rooms and Daily gave no instance id, so it isn't stopped (a room-wide stop could hit another recording). Once a day per recording. | **Any production occurrence:** check the call in Daily's dashboard and stop it by hand if needed. |
| warning | `The session recording reconciler stopped early; the next run carries on.` | reconciler | `reason`: the 100-call budget was spent, or Daily answered 429. | Every run for an hour: Daily is rate limiting or there's a backlog -- check Daily's status and the counts. |
| warning | `Could not list the recording provider's recordings.` | reconciler | Daily's list call failed (at most once an hour per provider). Recordings without a provider id are not judged meanwhile. | Several hours in a row: check the API key and outbound HTTPS to `api.daily.co`. |
| warning | `Daily's recordings list was longer than one reconciler run reads` | `DailyRecordingProvider` | More than 1,000 recordings at Daily: the listing isn't complete, so nothing is judged by absence. | Every run: Daily's copies aren't being deleted -- look for a failing copy-in or delete. |
| warning | `Daily's recordings list is not newest first, as assumed (SCRUM-317)` | `DailyRecordingProvider` | The order assumption is wrong (harmless: the listing reads to its cap regardless). | Note it for SCRUM-317. |
| warning | `Could not reconcile a provider recording.` / `Could not settle a session recording with its provider.` / `Could not stop a session recording after recording was switched off.` | reconciler | One item or row threw (context names it); the rest went ahead and it's retried every run. | The same id for an hour or more. |
| warning | `A deleted or failed session recording's provider copy could not be deleted yet.` | reconciler | Daily still holds a copy we've deleted (once a day per recording). Normal for a few minutes after a stop. | Same `session_recording_id` two days running: delete it in Daily by hand. |
| warning | `A session recording's provider copy could not be deleted yet; the reconciler will retry.` (SCRUM-493: one message for the delete path and the copy-in) / `A session recording being deleted could not be stopped at the provider; the reconciler will stop it.` / `A recording stopped while starting could not be stopped at the provider` | `DeleteSessionRecordingAction`, `StartSessionRecordingAction` | The provider side of a delete is left to the reconciler; the row is already deleted. | A spike only. |
| warning | `A session recording failed at the provider.` | reconciler | A stuck recording was marked failed (context: `was`). | More than a few a day. |
| warning | `A session recording is still being processed by the provider an hour after it stopped.` | reconciler | Once a day per recording. | Look at it in Daily's dashboard. |
| warning | `The session recording reconciler is switched off (RECORDING_RECONCILE_ENABLED)` | `recordings:reconcile` | The kill switch is on (once a day). | Turn it back on once the incident is over. |
| error | `A session recording could not be started at the provider.` | `StartSessionRecordingAction` | The start call failed; the recording is `failed` (not retried). | More than a few a day: check Daily. |
| error | `A session recording could not be stopped at the provider; the reconciler will keep trying.` | `StopSessionRecordingJob::failed()` | Every retry failed; the recording may still be running at Daily. | Any: check the call; the reconciler re-sends the stop every run. |
| error | `The session recording reconciler failed.` | `routes/console.php` (`onFailure`) | The whole run threw. | Two runs in a row. |
| info | `Session recordings reconciled.` | reconciler | The run's counts (`adopted`, `unknownDiscarded`, `unstoppable`, `foreignIgnored`, `ambiguous`, `providerCopiesDeleted`, `stoppedSwitchedOff`, `settled`, `awaitingProvider`, `failed`, `roomsSecured`, `expired`, `withdrawnDeleted`, `therapyDeleted`, `stoppedSessionOver`, `backstopSkipped`, `keptForComplaint`, `adminDeleted`, `copyInQueued` (SCRUM-493: copy-ins queued again for recordings left at processing -- above 0 means the queued copy-in failed or the `recordings` queue is behind), `copyInGaveUp` (copy-ins abandoned after repeated re-queues; the recording is failed), `errors`; the SCRUM-491 ones (`keptForComplaint`: a deleted therapy's recordings kept because a complaint is open): `expired` should normally be **0** -- the delayed `ExpireSessionRecordingRequestJob` ends requests on time, so a non-zero count means the queue worker is down or the queue is backed up; `withdrawnDeleted`/`therapyDeleted` above 0 mean a queued delete failed and the reconciler finished it; `stoppedSessionOver` above 0 means a session ended on a path without its own stop hook). | Dashboard. `foreignIgnored` above 0 in production means another environment shares the Daily domain -- break the "one domain per environment" rule's cause. |
| info | `The recording provider lists recordings outside this environment's rooms; they were left alone.` | reconciler | Once a day. | As `foreignIgnored`. |
| warning | `A session recording could not be stopped when its call ended; retrying from the queue.` | `StopVideoSessionRecordingsAction` (SCRUM-491) | Ending the call or taking a person out couldn't stop the recording at the provider; `StopSessionRecordingJob` retries it. | A spike only; the job's own error line follows if every retry fails. |
| warning | `A session recording could not be stopped at the provider; it is retried.` | `EndSessionRecordingsAction` (SCRUM-491) | A withdrawal, a session ending or a therapy deletion couldn't stop one recording at the provider (context: `session_recording_id`); the queued job retries, then the reconciler. | A spike only. |
| error | `A session recording that must be deleted could not be deleted yet; it is retried.` | `EndSessionRecordingsAction` (SCRUM-491) | After a withdrawal (`reason` `CONSENT_WITHDRAWN`) or a therapy deletion (`THERAPY_DELETED`), a recording couldn't be deleted -- usually our file on the disk (context: `session_recording_id`, `reason`). The withdrawal itself is saved; the job retries, then the reconciler every run. | **Any production occurrence:** a recording that must be gone still exists -- check the disk; the same id again means the retries fail too. |
| error | `A withdrawn session's recordings could not all be deleted from the queue; the reconciler will keep trying.` / `A session's recordings could not be stopped or deleted from the queue; the reconciler will keep trying.` | `DeleteWithdrawnSessionRecordingsJob::failed()`, `EndSessionRecordingsJob::failed()` (SCRUM-491) | Every try of the job failed (context: `session_id`, and `reason` for the second). | **Any production occurrence** for the first (a withdrawn recording still exists); the reconciler's `withdrawnDeleted`/`therapyDeleted`/`stoppedSessionOver` counts show it being finished. |
| warning | `Could not end expired requests to record.` / `Could not end a session's recordings that must stop or go.` | reconciler (SCRUM-491) | The consent sweep, or one of its backstop steps (context `step`: `withdrawnDeleted`, `therapyDeleted`, `stoppedSessionOver`), threw; retried every run. | Two runs in a row. |
| error | `A session recording that must stop or be deleted keeps failing; the reconciler skips it for a day.` | reconciler (SCRUM-491) | A backstop step (context `step`) failed to end this recording 5 runs in a row; it is skipped (`backstopSkipped`) until a day after its last failure, then retried. Once a day per recording. | **Any production occurrence:** look at it by hand -- for `withdrawnDeleted`/`therapyDeleted` a recording that must be gone still exists. |
| notice | `An administrator deleted a therapy.` | `DeleteTherapyAction` (SCRUM-491) | An administrator the therapy doesn't involve deleted it, either kind (context: `admin_user_id`, `therapy_type`, `therapy_id`, `recordings_deleted_now`, and `session_ids` when they ticked "Also delete this therapy's recordings now"). The audit record of administrator deletions -- keep it with the logs' normal retention. | Not an alert; review if unexpected. |
| notice | `An administrator involved in a therapy asked to delete its recordings with it; ignored.` | `DeleteTherapyAction` (SCRUM-491) | The box was ticked by an administrator the therapy involves in oversight -- a participant, or a guardian of its client (context: `admin_user_id`, `therapy_id`). | Any occurrence: worth a look. |
| notice | `A withdrawal from session recording was deferred by an open complaint; the recordings are kept until it closes.` / `A client's withdrawal deleted session recordings held by an open complaint.` | `WithdrawSessionRecordingConsentAction` (SCRUM-491) | A withdrawal met an open complaint (context: `session_id`, `session_recording_ids`, `report_ids`). The admin reviewing those reports should know. | Not an alert; check the reports named. |
| notice | `A session recording held by an open complaint was deleted: the hold reached its limit.` | reconciler (SCRUM-491) | `RECORDING_COMPLAINT_HOLD_MAX_DAYS` passed with the complaint still open (context: `session_recording_id`, `session_id`, `report_ids`). | Any occurrence: the complaint has been open a long time -- check it. |
| info | `A deleted therapy's session recording was kept because of an open complaint.` | `EndSessionRecordingsAction` (SCRUM-491) | Context: `session_recording_id`, `session_id`, `report_ids`, `expires_at`. | Dashboard. |
| warning | `A finished session recording is waiting to be copied in: recording is switched off.` | `CopyInSessionRecordingAction` (SCRUM-493) | Recording was switched off while this one was being processed; it waits at the provider (once a day per recording). | Switch recording back on, or delete it (`DELETE /sessions/{id}/recordings` as a participant). |
| info | `A session recording was deleted while it was being copied in; the copy was discarded.` | `CopyInSessionRecordingAction` (SCRUM-493) | A withdrawal or delete won the race; the file just stored was deleted. | Not an alert. |
| error | `A session recording could not be copied in from the queue; the reconciler will queue it again.` | `CopyInSessionRecordingJob::failed()` (SCRUM-493) | Every try failed (download, size/checksum check, or the disk). The provider still holds the file. | Any production occurrence: check the disk and outbound HTTPS; the reconciler's `copyInQueued` count shows it being retried. |
| error | `A session recording could not be copied in after repeated attempts; it is marked failed.` | reconciler (SCRUM-493 review R5) | The copy-in was re-queued `COPY_IN_REQUEUES_BEFORE_FAILED` (6) times and never finished; the recording is `failed` and Daily's copy is deleted by step 2 -- it is lost. Counted in `copyInGaveUp`. | **Any production occurrence:** check the `queue-recordings` worker, the disk and outbound HTTPS to Daily's download host. |
| error | `A deleted or failed session recording's file could not be deleted; the next sweep retries.` | `SweepExpiredSessionRecordingsAction` (SCRUM-493 review R2, N1) | A deleted or recently failed recording's file (or a copy-in file under its prefix) is still on the disk. | **Any production occurrence:** a recording that must be gone still exists -- check the disk. |
| warning | `A failed session recording's files could not be deleted; the sweep retries.` | reconciler (SCRUM-493 N1) | A recording just marked failed still has a copy-in file under its prefix; the hourly sweep retries for two days. | The same id two runs in a row: check the disk. |
| error | `An expired session recording could not be deleted; the next sweep retries.` | `SweepExpiredSessionRecordingsAction` (SCRUM-493) | A recording past its due date, or a deferred deletion nothing holds any more (SCRUM-494), is still there (usually the disk). | **Any production occurrence.** |
| notice | `A session recording held by an open complaint was deleted: the hold reached its limit.` | `SweepExpiredSessionRecordingsAction` (SCRUM-493) | As the reconciler's line of the same name. | As above. |
| info | `Expired session recordings swept.` | `recordings:sweep` (SCRUM-493) | Counts: `dueDatesSet`, `deleted`, `held` (past due but kept by an open complaint), `withdrawnDeleted` (SCRUM-494: deferred withdrawals, deletes or erasures that nothing holds any more, deleted as `consent_withdrawn` -- also done by the reconciler, whichever runs first), `filesCleaned` (deleted rows whose file a failed delete had left -- above 0 means the disk refused a delete earlier), `tempFilesPruned` (stale copy-in downloads), `errors`. | Dashboard; `held` growing for weeks means a complaint left open. |
| error | `The session recording retention sweep failed.` | `routes/console.php` (`onFailure`) | The whole sweep threw. | Two runs in a row. |
| error | `A closed account's session recordings could not all be withdrawn.` | `EraseUserSessionRecordingsAction` (SCRUM-493) | Closing or anonymising an account couldn't withdraw one session's recordings (context: `session_id`); anonymisation tries again. | **Any production occurrence.** |
