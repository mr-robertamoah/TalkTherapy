# Production behind a proxy: checklist

Production will sit behind a load balancer, CDN or reverse proxy (the user, 2026-11-09). Several safeguards
depend on the settings below. If they're wrong, things fail quietly: sign-ups are limited site-wide,
everyone shares one urgent-help limit, email verification links return 403, or health checks fail.
Check every item before going live.

## Settings

- [ ] **`APP_ENV=production`** (or another name that isn't `local` or `testing`). Laravel turns the
  trusted-host check off for `local` and `testing`, so a deployed environment must never use either.
- [ ] **`APP_URL`** is the real public URL, over **https**, with no trailing path. Every absolute link (emails,
  redirects, notification links) is built on it (SCRUM-397). If it's missing, the default
  `http://127.0.0.1:8000` makes every real request a 400.
- [ ] **Mail goes to Mailgun, not Mailpit** (SCRUM-413): in the deployed `.env`, the Mailgun `MAIL_HOST` / `MAIL_PORT` /
  `MAIL_USERNAME` / `MAIL_PASSWORD` lines (commented in `.env.docker.example`) replace the `mailpit` ones, and
  `MAIL_FROM_ADDRESS` is a real sender on that domain. Otherwise verification and password-reset emails never arrive.
- [ ] **`SUPPORT_EMAIL`** is a monitored mailbox (SCRUM-579), e.g. `info@talktherapy.org` once it exists. It is the
  address the privacy page shows and the emails that say "contact TalkTherapy support" name. Unset or invalid, it falls
  back to `MAIL_FROM_ADDRESS`, which is often a no-reply sender nobody reads.
- [ ] **`TRUSTED_PROXIES`** lists the proxy's own addresses or CIDR ranges, comma-separated (SCRUM-395/400/138). For a
  CDN such as Cloudflare, that is its published ranges.
  - Wildcards (`*`), `REMOTE_ADDR`, `PRIVATE_SUBNETS`, ranges wider than /8 (IPv4) or /29 (IPv6) and IPv4-mapped IPv6
    ranges are ignored, so they never trust everyone. Each one ignored logs `TRUSTED_PROXIES entries ignored.` at boot.
  - Only the visitor's address, port and scheme are taken from the proxy (`X-Forwarded-For/-Port/-Proto`), not
    `X-Forwarded-Host` or `-Prefix`.
  - On Laravel Forge or Vapor hosts (`*.on-forge.com`, `*.on-vapor.com`) or Laravel Cloud, Laravel itself trusts every
    proxy when this is empty. Set it explicitly there.
  - Check after deploying: sign in from two networks and confirm the admin's user list (or the logs) shows different
    addresses, not the proxy's.
  Without it every visitor looks like the proxy, which gives:
  - 10 sign-ups an hour for the whole site;
  - one urgent-help per-address limit for everyone;
  - one "Contact us" limit for the whole site (5 a minute, 20 a day, SCRUM-580), so guests' messages are refused;
  - `http` instead of `https` on incoming requests.
- [ ] **`TRUSTED_HOSTS`** is empty, or lists bare hostnames that never serve pages, such as a health-check
  name. A second public domain (for example `www.`) should be **301-redirected at the proxy**, not listed:
  pages served on it would post to `APP_URL`'s host, and the session cookie wouldn't follow.

- [ ] **Shared database stores (SCRUM-504, T10)** wherever the app runs in more than one container or the containers
  are replaced on deploy (Kamal roles, staging, production -- not needed for the single-box Docker dev setup):
  - `CACHE_STORE=database` (tables `cache` / `cache_locks`): `Cache::lock` users, `ShouldBeUnique` jobs, the
    urgent-help push bookkeeping and the `queue:restart` / `reverb:restart` signals.
  - `CACHE_LIMITER_STORE=scheduler_database`: the rate limiters (sign-up, urgent help, messages), kept out of the
    default store so the deploy's `cache:clear` doesn't reset them. Unset, they use the default store.
  - `SESSION_DRIVER=database` with `SESSION_TABLE=http_sessions` (the default). Never `sessions`: that is the
    therapy sessions table.
  - `SESSION_ENCRYPT=true`: the payload in `http_sessions` can carry a failed form's old input (journal entries,
    notes). Switching it on (or off) signs everyone out once.
  - `SCHEDULER_CACHE_STORE=scheduler_database` (tables `scheduler_cache` / `scheduler_cache_locks`): the scheduler's
    once-only keys and heartbeat, every task's `onOneServer()` / `withoutOverlapping()` lock, and the video join locks.
    Its own tables, so the deploy's `cache:clear` (default store only) leaves them alone.
  - `APP_MAINTENANCE_DRIVER=cache` with `APP_MAINTENANCE_STORE=scheduler_database` (the default store when unset).
    Not the default `database` store: the deploy runs `cache:clear` while the site is down, which would bring it
    back up mid-deploy.
  - The daily `prune-database-cache` task (`php artisan cache:prune-database`) deletes expired rows from these tables;
    the stores never do it themselves.
  - Cached values are never unserialized into objects (`cache.serializable_classes` is `false`): cache only scalars
    and arrays.
  - **Before the first production deploy:** check the target database has none of the tables yet, so the migrations
    can create them -- `SHOW TABLES WHERE Tables_in_<db> IN ('cache', 'cache_locks', 'http_sessions',
    'scheduler_cache', 'scheduler_cache_locks');` returns no rows. A leftover from an earlier install fails
    `migrate`; check what it is before dropping it.
  - **After every deploy that replaces the scheduler:** once the old scheduler container has stopped, run
    `php artisan schedule:clear-cache`. A scheduler killed mid-task leaves its `withoutOverlapping()` lock in the
    database; every one has a short expiry (at most 120 minutes), and this frees them at once.
  - **Switching an existing environment from the file stores**, in this order:
    1. Deploy the code with the old values. Its migrations (`2026_12_22_100005`-`100007`) create `http_sessions`,
       `cache`, `cache_locks`, `scheduler_cache` and `scheduler_cache_locks`. The cache maintenance driver needs
       them, and `deploy.sh` runs `artisan down` before `migrate`, so the values can't change in the same deploy.
    2. Make sure the site is up (`artisan up`): a "down" file left by the file driver is never read once the driver
       is `cache`.
    3. Stop the scheduler (and the queue workers), so nothing runs between the old store and the new one.
    4. Set the values above, `php artisan config:clear` (and `config:cache` if used).
    5. `php artisan schedule:clear-cache`.
    6. Restart php-fpm, then start the queue workers, the scheduler and Reverb.

    Expect, once:
    - **everyone is signed out** (file sessions aren't carried over);
    - rate limiters start from zero;
    - the scheduler's once-only keys start empty, so a reminder due in the next window can go out a second time
      (the same effect as a lost file store); switching outside reminder-heavy hours keeps that small.
  - **Rollback:** switch every environment back to the file stores first (the old values, `config:clear`, restart),
    then roll back code as usual; the tables can stay (nothing reads them). **Never roll back these migrations while
    the site is in maintenance mode or while any environment still uses the database stores** -- dropping the tables
    would lose the maintenance flag (the site comes back up), every session and the scheduler's locks and keys.

- [ ] **Websockets (Reverb)** accept connections only from `APP_URL`'s host plus `TRUSTED_HOSTS` (SCRUM-403), or
  from `REVERB_ALLOWED_ORIGINS` if set. If the pages are served from another host than `APP_URL`'s, real-time
  updates (chat, the bell, urgent help rings) silently stop. Restart the `reverb` container after changing
  any of these.

- [ ] **Web push for urgent help (SCRUM-399), if switched on (`HELP_PUSH_ENABLED=true`):**
  - `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` generated once with `php artisan push:vapid-keys`, stored as secrets,
    **backed up and never rotated casually** -- new keys silently end every counsellor's device subscription.
  - `VAPID_SUBJECT` a real `mailto:` the push services can reach.
  - **Whatever supervises the production queue worker** (the EC2 supervisor/systemd unit -- not in this repo;
    `docker/queue/supervisord.conf` only covers Docker) runs `queue:work --queue=urgent,default`. A worker on the
    default queue alone never sends a push: the jobs sit in `urgent` without any error.
  - The PHP on the host has `curl`, `openssl` and `mbstring` (`php -m`) -- minishlink/web-push requires them, and a
    missing one fails `composer install` mid-deploy, leaving the site in maintenance mode. `bcmath` or `gmp` makes
    sending faster.
  - After changing `HELP_PUSH_ENABLED` or the keys in the env file: `php artisan config:clear` and
    `php artisan queue:restart` -- the running worker keeps the config it started with.
  - Rotating `APP_KEY` goes through `APP_PREVIOUS_KEYS`: devices are stored encrypted, and without the old key every
    push job fails to decrypt them.
  - nginx serves `/sw.js` with `Cache-Control: no-cache` and `/manifest.webmanifest` as `application/manifest+json`
    (docker/nginx/default.conf).
  - Outbound HTTPS from the queue workers to the push services (Google FCM, Mozilla, Apple, Microsoft) is allowed, and
    `HELP_PUSH_ENDPOINT_HOSTS` (the allowlist a device's address must match) left at its default unless a browser's
    push service is missing from it.
  - With queue workers on more than one host, the cache store is shared (redis or database, not `file`): who was pushed
    for each request is kept there, so the withdrawal reaches them all. A `cache:clear` loses it -- rings already sent
    then stay on devices until they expire or are tapped.
- [ ] **Two-factor sign-in (SCRUM-34):**
  - Each account's authenticator secret is encrypted with `APP_KEY`, and its recovery codes are hashed with it. Keep
    the old key in `APP_PREVIOUS_KEYS` for good (nothing re-encrypts them); losing it means every account with
    two-factor on needs it reset. Changing `APP_KEY` also signs everyone out (each session's check is keyed with it).
  - The host PHP has `iconv` (bacon/bacon-qr-code; built into the usual packages).
  - Setup is shown by default. Check the production `.env` doesn't still say `TWO_FACTOR_ENABLED=false` (an earlier
    example suggested it) unless it should stay hidden; after changing it, `php artisan config:clear`. Off hides
    setting it up only: accounts that have it are still asked for the code and can still manage it.
  - Requiring it for administrators (SCRUM-34d) is off until `TWO_FACTOR_ADMINS_REQUIRED_FROM` is set to a date --
    `YYYY-MM-DD` only, starting at 00:00 in `APP_TIMEZONE` (UTC by default); anything else (including `false`) is off.
    Order:
    1. Deploy with it unset and `TWO_FACTOR_ENABLED` on.
    2. Set a date some weeks out; `php artisan config:clear`. Administrators without it now see a reminder.
    3. Before the date, count who's left and chase them:
       `php artisan tinker --execute='echo App\Models\User::whereHas("administrator")->whereNull("two_factor_confirmed_at")->count();'`.
       Every super administrator should have it on and have kept their recovery codes.
    4. From the date, administrators without it are sent to their profile to set it up (they stay signed in; admin
       pages, actions and admin powers wait). To stop requiring it: unset it (or move the date) and `config:clear`.
  - **Resets wait (SCRUM-424)**: a reset from the admin users list or `user:two-factor-reset` is *scheduled* and
    applies after `TWO_FACTOR_RESET_WAIT_HOURS` (default 48) -- and only once the warning email has gone out -- unless
    the person cancels it. The scheduler applies them (`apply-due-two-factor-resets`, every minute): with the
    scheduler, the queue or mail down nothing applies (late, never early). Leave the variable unset unless there's a
    reason; after changing it, `config:clear` (Docker: `docker compose up -d --force-recreate php queue`); it affects
    resets asked for afterwards.
  - The way back for an administrator (a super administrator too) who lost their phone and recovery codes is the
    server: `sudo -u www-data php artisan user:two-factor-reset <username|email> --reason=<ticket>` (or `<id> --id`;
    asks first; `--force` skips the question for a non-interactive run such as SSM Run Command, except for an account
    without a verified email). It schedules the reset; `--cancel` stops one. `--now` applies at once -- break-glass
    (say, the last super administrator locked out): it needs an interactive terminal (SSM Session Manager, not Run
    Command), a `--reason`, and refuses `--force`. Confirm who the person is first
    (`documentation/operations/two-factor-reset-identity-check.md`), and make sure more than one person has interactive
    Session Manager access before setting the date. A code rollback past SCRUM-34d removes this command -- keep another
    way to reset an administrator's.
  - Rolling back SCRUM-424: roll back the code, not the migration -- old code ignores `two_factor_resets`, so waiting
    resets just never apply (and resets are immediate again). Dropping the table loses the waiting resets and their
    record; dump it first (`mysqldump <db> two_factor_resets`). To stop all waiting resets in an emergency:
    `UPDATE two_factor_resets SET cancelled_at = NOW(), cancel_reason = 'server' WHERE applied_at IS NULL AND cancelled_at IS NULL;`
  - A code rollback past SCRUM-34b would let accounts with two-factor in with the password alone -- roll back with
    the switch instead, and count them first (`users.two_factor_confirmed_at` not null).
  - `LOG_LEVEL` is `notice` or lower (`info`, `debug`): the reset lines (`… reset requested by an administrator`,
    `… requested on the server`, `… applied`, `… cancelled`, `… cancelled on the server`, and `Two-factor sign-in reset
    on the server` for `--now`; monitoring.md) are, with the `two_factor_resets` table, the record of resets, and a
    higher level drops them.
  - Queue workers restart on deploy (`deploy.sh` does): the security notices are queued, and an old worker doesn't know
    the newer kinds.
  - SCRUM-433, `EMAIL_STOP_RESTORE_DAYS` (optional, 7-90, default 30): "This wasn't me" on an account with no email
    puts its remembered address back only if it was remembered that recently. After changing it, `config:clear` (or
    in Docker `docker compose up -d --force-recreate php queue`). Before deploying, count the accounts that will go
    to support instead (remembered before SCRUM-433, so no date) and brief support:
    `SELECT COUNT(*) FROM users WHERE email IS NULL AND last_verified_email IS NOT NULL AND last_verified_email_at IS NULL;`
  - SCRUM-36/38, the private journal: `APP_KEY` encrypts every journal entry and nothing re-encrypts them. Rotate it
    only with the old key kept in `APP_PREVIOUS_KEYS` (for good), and back the key up apart from the database -- a
    database backup without it recovers no journal (the page and the data copy then fail with `DecryptException`).
  - SCRUM-38, PDF export (dompdf): the host's PHP has `dom` and `mbstring` (`php -m`; `gd` recommended) -- without them
    `composer install` fails mid-deploy and the site stays in maintenance mode. php-fpm `memory_limit` at least 384M,
    and nginx `fastcgi_read_timeout` / FPM `request_terminate_timeout` at least 90s for `POST /profile/journal/export`
    (capped at about 7 seconds of work, but a slow CPU stretches it). With more than one app host, set `CACHE_STORE`
    to database (SCRUM-504) so the one-export-at-a-time lock is shared.
  - SCRUM-40, notification choices: applied by an auto-discovered listener (`ApplyNotificationChoices`). `deploy.sh`
    doesn't cache events; if `event:cache` or `optimize` is ever run, run it on every deploy (a stale cache drops the
    listener and switched-off notifications go out anyway), and `event:clear` before rolling back.
  - Rolling back SCRUM-36/40: roll back the code, not the migrations -- the old code ignores `journal_entries` and
    `users.notification_channels`. Dropping `journal_entries` deletes people's private journals for good; dump it first.
  - SCRUM-437, counsellor notes encrypted at rest: the deploy that brings `2026_12_05_100000` rewrites every
    `session_notes` / `message_notes` row (soft-deleted too) under maintenance mode, at about 300-500 rows a second
    (measured). Before promoting to `main`: count them
    (`SELECT (SELECT COUNT(*) FROM session_notes) + (SELECT COUNT(*) FROM message_notes);`) -- over about 500,000, run
    the migration by hand in a maintenance window (`artisan down` / `migrate --force` / `up` over SSM) rather than in
    the 60-minute CI deploy; free disk for one more copy of each table; dump the two tables first
    (`mysqldump --single-transaction <db> session_notes message_notes | gzip > notes-pre-437.sql.gz` -- plaintext
    clinical notes: keep it encrypted and delete it once the deploy is confirmed; older backups also still hold them).
    If it stops partway the site stays in maintenance mode: fix the cause and re-run -- rows already encrypted are left
    alone. Never rotate `APP_KEY` in the same deploy. From here on `APP_KEY` (with `APP_PREVIOUS_KEYS` kept for good
    when it rotates) is the only way to read any counsellor note or check-in answer.
  - Rolling back SCRUM-437: never by deploying an older commit (the notes stay encrypted and the old code shows
    ciphertext). By hand, with the new code still checked out: `artisan down`, then roll back only that migration
    (`migrate:rollback --path=database/migrations/2026_12_05_100000_encrypt_session_and_message_notes_content.php --force`
    -- it refuses if any note doesn't decrypt with the current key), then check out the previous SHA. Never a plain
    `migrate:rollback`: the batch may also hold `outcome_check_ins` and the journal's tables.
  - SCRUM-37, outcome check-ins: off in production unless `CHECK_INS_ENABLED=true` (every route a 404, the panel
    hidden). Switch it on only after the clinical and legal wording is approved, then `config:clear` (Docker:
    `docker compose up -d --force-recreate php queue`). The self-harm attention notice goes on the `urgent` queue, so
    that worker must run. Before switching it off again, check no attention answer is left unacknowledged:
    `SELECT COUNT(*) FROM outcome_check_ins WHERE needs_attention = 1 AND attention_acknowledged_at IS NULL;`
  - **SCRUM-600, organisations: `ORGANIZATIONS_ENABLED`** (default **off** when unset; `.env.example` and
    `.env.docker.example` leave it commented out, so a server built from them has organisations off). Off, every
    organisation route is a 404 and no page mentions organisations. `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` is a
    sub-flag: it is on only when `ORGANIZATIONS_ENABLED` is on too, and does nothing otherwise. After changing either:
    `config:clear` (or `config:cache`) and `queue:restart` (Docker: `docker compose up -d --force-recreate php queue`)
    -- the scheduler and the workers read it too. See `documentation/features/organizations-feature-flag.md`.
    - [ ] **Before deploying SCRUM-600:** on every server that should keep organisations, set
      `ORGANIZATIONS_ENABLED=true` first -- without it they disappear with this deploy. Leave it unset only where they
      are meant to be off.
    - [ ] **The February 2027 first-access test server has organisations off** (the purpose of SCRUM-600): confirm
      `ORGANIZATIONS_ENABLED` is not `true` there.
    - **Switching it off on a server that already has organisations deletes nothing.** Members an organisation covered
      pay as individuals from their next session or payment (a member's own checkout waits while a charge to their
      organisation's card for the same thing is still pending). Open organisation invoices are **paused, not
      cancelled**: the daily settlement (`settle-due-organization-invoices`) and the compensation-request reminders and
      expiry are logged no-ops ("Organisations are switched off on this server (ORGANIZATIONS_ENABLED) -- skipped.").
      **No invoice line is written while off.** Known loss: a session that started under a retainer before the
      switch-off and is held after it is billed to no organisation, and its counsellor earns nothing from the
      organisation for it (see "Switching it back on" for the SQL to find them).
      No organisation notification is sent, except the two about money already moved (an organisation-financed
      payment refunded, an organisation payout's outcome).
    - **Kept running while off:** `reconcile-stale-org-charges` (it only records the outcome of charges already in
      flight, as the Paystack webhook does) and the webhooks themselves. A member's own checkout for the same thing
      waits while such a charge is pending, for at most `ORG_STALE_CHARGE_ALERT_AFTER_HOURS` (24 by default).
    - **When "An organization charge is still unresolved after the alert period; follow up by hand." is logged**
      (on every run from then on, with the transaction id and reference): look the reference up in the Paystack
      dashboard (Transactions, search by reference).
      - Paystack shows it **successful** (or failed): run `php artisan payments:reconcile-stale-org-charges` -- once
        Paystack answers the lookup, it records the outcome itself.
      - Paystack has **no such transaction**, or it is abandoned: record it failed by hand (the member can then pay
        themselves):
        `docker compose exec -u www-data -e HOME=/tmp php php artisan tinker --execute="App\Actions\Transaction\RecordTransactionStatusAction::new()->execute(App\Models\Transaction::findOrFail(ID), 'FAILED', 'RECONCILE', 'Not found at Paystack (checked by hand).');"`
        -- replace `ID`; on the production image, run the same `artisan tinker --execute` in the web role.
    - **Money already queued at switch-off:** a settlement job already in the queue (`ProcessOrganizationInvoiceSettlementJob`)
      still makes its card charge. A queued organisation payout is **marked failed** ("Not sent: organisation payouts
      are switched off."), not paused -- start it again once the switch is back on.
    - A billing suspension from a failed settlement **can't be lifted while off** (Organisation billing is a 404).
    - Before switching it off, check what is paused: `SELECT id, organization_id, period_end FROM organization_invoices
      WHERE status IN ('OPEN', 'FAILED');` (an open one past its period settles on the first daily run after it is back
      on; a failed one waits for an administrator's retry on Organisation billing, as before).
    - **Switching it back on after a long pause:** coverage applies from the next session or payment, hidden requests,
      join links and notifications come back, and
      - every open invoice whose period has closed is charged at the **next 03:00 run -- several months at once** after
        a long pause. Tell those organisations first:
        `SELECT organization_id, COUNT(*), MIN(period_start) FROM organization_invoices WHERE status = 'OPEN' AND period_end < CURDATE() GROUP BY organization_id;`
      - sessions held while it was off by members an organisation's retainer covered before the switch-off were billed
        to no one. To bill any by hand, list them (replace the two dates with when it went off and back on):
        `SELECT s.id, s.for_type, s.for_id, s.end_time FROM sessions s WHERE s.status = 'HELD' AND s.end_time BETWEEN '<off>' AND '<on>' AND s.payment_type = 'PAID' AND NOT EXISTS (SELECT 1 FROM organization_invoice_lines l WHERE l.session_id = s.id);`
        then keep those whose client is an active retainer member of an organisation with an active affiliation to the
        session's counsellor (Admin > Organisations) and who didn't pay for it themselves (no SUCCESS `transactions` row
        for the session, or for the therapy when it is paid per therapy).
      - compensation requests past their expiry expire at **02:15 without a reminder**. List them first, and tell
        the parties if needed:
        `SELECT id, from_type, from_id, to_type, to_id, expires_at FROM requests WHERE type = 'ORGANIZATION_COUNSELLOR_COMPENSATION_CHANGE_REQUEST' AND status = 'PENDING' AND expires_at <= NOW();`
    - **Rollback:** deploying a SHA from before SCRUM-600 turns organisations fully back on whatever the variable says
      (that code doesn't read it) -- including the 03:00 settlement. Check `SELECT COUNT(*) FROM organization_invoices
      WHERE status = 'OPEN' AND period_end < CURDATE();` first, and tell those organisations before rolling back.
  - SCRUM-434, support: someone writing from an account's long-remembered address (warnings there now say only to
    contact support) is **not** proof they own the account -- that mailbox may have passed to someone else. Check who
    they are another way (`two-factor-reset-identity-check.md`; the account's identity-check records) before setting
    an address or a password on it.
  - Rolling back SCRUM-433: roll back the code, not the migration -- older code ignores `last_verified_email_at`. The
    SCRUM-431 drop (`2026_12_02_100000`) and this add (`2026_12_03_100000`) reach production in the same deploy, so
    they share a migrate batch: never a plain `migrate:rollback` -- `--step=1` undoes only this one (and loses every
    date, so no address is put back afterwards; dump `id, last_verified_email_at` first).
  - `LOG_LEVEL` `notice` or lower also keeps `Data copy downloaded` (SCRUM-432) and the stop line's `email_restored` /
    `has_email` (a warning).
  - SCRUM-432, streamed downloads: `POST /profile/your-data/download` writes the file as it goes
    (`X-Accel-Buffering: no`). The production nginx must honour that header (no `fastcgi_ignore_headers
    X-Accel-Buffering`), any proxy, load balancer or CDN must not buffer or cache that route, and php-fpm needs no
    `request_terminate_timeout` shorter than a large export takes. Smoke-test one download after deploying (`jq .
    file.json`). To switch the download off without a code rollback: `location = /profile/your-data/download { return 503; }`.
- [ ] **Google sign-in (SCRUM-112; schema and switch from SCRUM-452):**
  - `GOOGLE_SIGN_IN_ENABLED` stays `false` (its routes are a 404) until both SCRUM-454 (sign-in) and SCRUM-455
    (linking) are merged and deployed. After changing it, `php artisan config:clear` (Docker:
    `docker compose up -d --force-recreate php queue`).
  - A Google Cloud OAuth client (type "Web application") for production, with its consent screen published (in
    "Testing" mode it admits only listed test users, at most 100). Only openid, email and profile are asked for, so no
    Google security review is needed; adding a logo starts brand verification.
    `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` live only in the deployed env file or secret store, never in git.
  - `GOOGLE_REDIRECT_URI` is registered on that client **exactly** -- character for character, scheme, host, path and
    any trailing slash -- and built on the https `APP_URL`. Google refuses any mismatch, and an `http` one means the
    proxy settings are wrong. Each environment that tries Google sign-in (testing, local) needs its own redirect URI on
    the client, or its own client.
  - SCRUM-455: `GOOGLE_CONNECT_REDIRECT_URI` -- connecting Google from the profile comes back to its own callback,
    `{APP_URL}/profile/google/callback` -- is registered on the **same** client as a **second** authorised redirect
    URI, exactly as above. While it's empty the profile offers no "Connect Google" (its routes are a 404); signing in
    with Google still works.
  - `TRUSTED_PROXIES` is correct (above): behind a proxy without it, the request looks like `http` and the callback URL
    Laravel builds won't match the registered one.
  - `users.password` is nullable from `2026_12_09_100000`: an account made with Google has no password, and every
    password check refuses it. The old code works with this schema, so rolling back the code needs no schema rollback.
    To undo the schema anyway: set `GOOGLE_SIGN_IN_ENABLED=false`, run `php artisan migrate:rollback
    --path=database/migrations/2026_12_09_100000_add_google_sign_in_to_users_table.php` on the **current** code
    (accounts without a password get a random one and reset it by email), then deploy the old code.
  - SCRUM-456: new usernames must be ASCII (`alpha_dash:ascii`); existing ones are left alone. **Run once around this
    release** (not a deploy gate): an administrator lists the existing non-ASCII usernames, to look for look-alikes of
    other accounts (MySQL 8):
    `SELECT id, username, created_at FROM users WHERE username REGEXP '[^ -~]' OR CHAR_LENGTH(username) <> LENGTH(username);`
    Don't shorten it to the `REGEXP` alone: under some collations look-alikes such as the Kelvin sign (K) or the long s
    (ſ) can match the ASCII range, and only the `CHAR_LENGTH` check (multi-byte characters) catches them. Any that
    impersonate someone are dealt with by hand (there is no username change in the app).
  - SCRUM-456: **review before deploying** the accounts whose stored date of birth is in the future -- with this release
    they count as age 0 (a minor), where the old maths counted the gap as an age (often an adult):
    `SELECT id, username FROM users WHERE dob > NOW();`
  - SCRUM-456 migrations: `2026_12_10_100000` adds `blocked_google_identities` (an HMAC of the Google id, keyed with
    `APP_KEY`, for accounts an administrator closed), `2026_12_10_110000` indexes `users.pending_email` and
    `users.last_verified_email`, `2026_12_10_120000` adds `two_factor_resets.google_only_confirmed_at`. Roll them back on
    the **current** code first (`php artisan migrate:rollback --step=3`), then deploy the old code -- the old code
    doesn't have these files. **Dropping `blocked_google_identities` lifts every block for good** (the Google ids aren't
    kept anywhere else): once any administrator has closed an account connected to Google, treat that table as
    do-not-drop and roll back only the other two (`--path=` each file).
  - SCRUM-456: rotating `APP_KEY` keeps blocks only while the old key is in `APP_PREVIOUS_KEYS`; each blocked Google
    account is re-hashed under the new key the next time it tries, so leave the old key there for a while after a
    rotation.
  - SCRUM-456 runbook, lifting one block (support, after a review), with the Google id (`sub`) from the person:
    `docker compose exec -u www-data -e HOME=/tmp php php artisan tinker --execute="echo App\Models\BlockedGoogleIdentity::lift('<sub>');"`
    (deletes its hash under the current and every previous key; prints how many rows went).
  - SCRUM-456 (optional): Laravel pads a failed sign-in to `auth.timebox_duration`, in **microseconds** (`200000` = 200
    ms, the default; not set in `config/auth.php`). Measure `Hash::check` (bcrypt) on the production hardware; if it
    is close to or above 200 ms, set `timebox_duration` in `config/auth.php` above it, so a password-less account's
    quick refusal can't be told apart from a wrong password.
- [ ] **`VIDEO_PROVIDER`** is `daily` or `chime`, never `fake` (SCRUM-458). The fake connects nobody and enforces
  nothing; outside `local`/`testing` it throws on every video join, so a call would never start.
- [ ] **Video reconnect (SCRUM-459):**
  - Rolling back SCRUM-459: roll back the code, not the migration -- older code ignores
    `video_session_participants.removed_at` (nullable, no backfill). To drop it anyway: on the **current** code,
    `php artisan down`, then
    `php artisan migrate:rollback --path=database/migrations/2026_12_11_100000_add_removed_at_to_video_session_participants_table.php --force`,
    then deploy the old code. The ADD and DROP are `ALGORITHM=INSTANT` on MySQL >= 8.0.29 (INPLACE, non-blocking,
    below that).
- [ ] **Session recording (SCRUM-29, from SCRUM-489):** leave `RECORDING_ENABLED` unset/`false` until SCRUM-364's
  legal review covers the recording wording and TT-3.4h's production storage is in place. Even when it's `true`,
  in production, staging or any environment other than local/testing, recording stays off (with a warning in the log
  naming what's missing) until the `session_recordings` disk is private S3 (driver `s3`, not public visibility, no
  `url`) and, on Daily, `RECORDING_WEBHOOK_SECRET` is set (`App\Support\SessionRecordingFeature`). The other settings
  (`RECORDING_RETENTION_DAYS` 1-365, default 30; `RECORDING_VIEWERS` `client,counsellor`;
  `RECORDING_ADMIN_VIA_COMPLAINT_REVIEW` `true`) are safe to leave at their defaults; changing one is logged with its
  reasoning in `documentation/decision-log.md`. The privacy policy (`legal.privacy.recordings.*`, SCRUM-494) assumes `RECORDING_VIEWERS=client,counsellor`
  and `RECORDING_ADMIN_VIA_COMPLAINT_REVIEW=true` (the retention and hold days are read from config): change its wording,
  through legal review, before changing either. The deploy that brings `2026_12_20_100001` creates append-only
  triggers (MySQL with binlog needs `log_bin_trust_function_creators=1`, as for the other append-only tables). If it
  fails with error 1419, set `log_bin_trust_function_creators=1` and re-run `php artisan migrate` (the table is only
  created once). `2026_12_20_100000` adds a CHECK constraint on `session_recordings.status` (MySQL 8.0.16+). Never roll
  back past `2026_12_20_100001` once recording has been live: it drops the consent record (its `down()` refuses in
  production).
- [ ] **Support messages and failed jobs (SCRUM-584):** `CONTACT_MESSAGE_RETENTION_DAYS` (default 365) is how long a
  support message is kept after it was marked handled and last answered; open ones are never deleted
  (`prune-contact-messages`, daily 03:15). Under 30 the run is refused and an error logged (1-29 pauses it). The privacy
  policy reads the same value. From this deploy, `prune-failed-jobs` (daily 03:45) runs `queue:prune-failed --hours=720`:
  **failed jobs are kept 30 days**, because their payloads can hold guests' email addresses.
  **Before promoting to `main`**, check what the first nightly run will delete:
  `SELECT COUNT(*), MIN(failed_at) FROM failed_jobs WHERE failed_at < NOW() - INTERVAL 30 DAY;` -- retry
  (`php artisan queue:retry <uuid>`) or export anything still needed before then.
- [ ] **Session recording providers and reconciler (SCRUM-490):**
  - **One Daily domain and API key per environment** -- never share production's with staging or local, and never run
    SCRUM-317's live tests against the production Daily account. New Daily rooms are named
    `{VIDEO_ROOM_PREFIX}session-...`. **Set `VIDEO_ROOM_PREFIX` explicitly** (recommended; e.g. `tt-prod-`, at most 40
    characters -- longer is cut, slugged). Unset, it defaults to the app name, `APP_ENV` and the `APP_URL` host (e.g.
    `talktherapy-production-talktherapy-com-`), which changes if any of those do. Rooms created before this deploy keep
    their old names.
  - `recordings:reconcile` runs **every 5 minutes whenever `VIDEO_PROVIDER=daily`, whatever `RECORDING_ENABLED` says**
    (background, `withoutOverlapping(30)`, `onOneServer`). It only ever touches recordings in this environment's own
    rooms (prefix and a `video_sessions` row): it deletes Daily's copies of our deleted/failed recordings always, and
    stops/deletes recordings in our rooms that we don't hold (unconsented by definition) whether or not recording is
    on -- a running one only by its instance id, never room-wide. At most 100 provider calls
    per run; a Daily 429 ends the run. `RECORDING_RECONCILE_ENABLED=false` is its kill switch (incidents only).
  - The scheduler host needs outbound HTTPS to `api.daily.co`. With more than one scheduler host or container, `SCHEDULER_CACHE_STORE`
    must be shared (`scheduler_database`, SCRUM-504) -- `onOneServer` and the reconciler's once-a-day warnings rely on it.
  - `RECORDING_MAX_DURATION_SECONDS` (900-10800, default 5400) caps every recording at Daily.
  - Keep `RECORDING_DAILY_ROOM_ENABLE_FOR_START` unset/`false` until SCRUM-317 proves both that Daily's REST start
    needs the room's `enable_recording` and that setting it to `null` clears it.
  - Migration `2026_12_21_100000` only adds two nullable columns (`start_sent_at`, `provider_ready_at`); safe to roll
    back with `--path=` (they're only reconciler bookkeeping).
- [ ] **Session recording consent flow (SCRUM-491):**
  - New routes `POST /sessions/{id}/video/recording` (ask, counsellor only, 6/min), `.../recording/{recordingId}/agree`
    (20/min) and `.../recording/withdraw` (20/min), each on its own throttle counter. All refuse while recording is off
    except withdraw, which never depends on `RECORDING_ENABLED`.
  - `RECORDING_CONSENT_WINDOW_SECONDS` (30-600, default 120): how long a request to record waits for both agreements
    before it ends as not recorded. Safe at the default.
  - A request's expiry is a delayed queue job (`ExpireSessionRecordingRequestJob`), so the queue worker must run;
    `recordings:reconcile` sweeps up any it missed (and deletes the recordings of any session where someone withdrew
    but the delete failed).
  - `RECORDING_DELETED_THERAPY_RETENTION_DAYS` (1-30, default 7): when a therapy is deleted while a session of it has
    an open complaint, that session's recordings are kept at most this long, and not deleted while the complaint is
    open. An administrator can tick "Also delete this therapy's recordings now" when deleting a therapy. Migration
    `2026_12_22_100002` adds four nullable columns to `session_recordings` (`kept_after_therapy_deletion_at`,
    `admin_delete_requested_at`, `admin_delete_requested_by`, `withdrawal_pending_at`).
  - `RECORDING_COMPLAINT_HOLD_MAX_DAYS` (1-365, default 90): the longest an open complaint keeps a recording past its due
    deletion. Under an open complaint only the client's withdrawal deletes at once; a counsellor's waits for the
    complaint to close (or this cap).
  - `RECORDING_MAX_ASKS_PER_SESSION` (1-10, default 3): how many times a counsellor may ask to record in one session
    (plus a wait of one consent window after a request runs out). Safe at the default.
  - Withdrawals, session ends and therapy deletions queue their provider work (`DeleteWithdrawnSessionRecordingsJob`,
    `EndSessionRecordingsJob`) on the **`urgent`** queue, so the `queue-urgent` worker (docker/queue/supervisord.conf)
    must run in production. Nothing provider-bound stays in the withdraw request, so it needs no special timeout.
  - Migration `2026_12_22_100000` only adds two nullable columns (`consent_expires_at`, `consented_at`) and an index;
    safe to roll back with `--path=` before recording is live. `2026_12_22_100001` adds
    `sessions.recording_status_version` (unsigned big int, default 0, added last -- instant on MySQL 8, no table copy);
    rolling it back only loses the broadcast ordering counter.
- [ ] **The production image (SCRUM-505, T4)** -- `docker/prod/`, see its `README.md`. Wherever it runs:
  - Built **per environment**: `VITE_APP_URL`, `VITE_REVERB_APP_KEY` (= `REVERB_APP_KEY`), `VITE_REVERB_HOST` (the public
    `ws.` host), `VITE_REVERB_PORT` (443), `VITE_REVERB_SCHEME` (`https`), `VITE_GOOGLE_API_KEY` are build args, compiled
    into the JavaScript. A staging image must never be deployed to production.
  - `APP_KEY` is set from the secrets: the container exits if it's empty and never generates one.
  - `LOG_CHANNEL=stderr` (the image's default) or a stack including `stderr` -- never `single`/`daily`: `storage/logs`
    is inside each container and lost on deploy.
  - The shared database stores above are set: each container has its own `storage/framework`.
  - Migrations run once per deploy from the `migrate` role (never on boot); the scheduler role runs in exactly one
    container; the worker role's stop timeout is at least 75 s.
  - `storage/app` is a volume mounted into `web`, `worker` and `scheduler`, owned by uid/gid 33 (`www-data`),
    `ug+rwX,o-rwx`, setgid directories. The container doesn't run as root and refuses to start if it can't write there.
  - `DB_HOST`/`DB_PORT` are the provider's (the start-up wait reads them, `DB_WAIT_TIMEOUT` default 60 s). For TLS to the
    database, mount its CA file and set `MYSQL_ATTR_SSL_CA` to its path.
  - `PHP_FPM_MAX_CHILDREN` (default 10) sized to the node's RAM.
  - `APP_DEBUG=false`: the container refuses to start with debug on under `APP_ENV=production`.
  - The proxy in front allows a request at least 320 s (kamal-proxy `response_timeout`). The data download can run
    for 300 s; php-fpm and nginx inside the image allow 310 s and 320 s.
  - The restart policy restarts on any exit (`unless-stopped`). A worker or web process that can't stay up stops its
    container on purpose, so that it is restarted.
  - Public uploads under `/storage/` are served only as images (`jpg`, `jpeg`, `png`, `webp`, `gif`, `avif`). Anything
    else there is a 404.
- [ ] **Session recording playback, retention and deletion (SCRUM-493):** one new env var, one migration, one new queue
  worker. **Before `RECORDING_ENABLED=true`, all of these must hold:**
  - [ ] **BLOCKING, tied to SCRUM-317:** `RECORDING_DOWNLOAD_HOSTS` (default `daily.co`) lists Daily's exact download
    host. If SCRUM-317 shows Daily's access links (or their redirects) go to an S3 bucket, add that bucket's exact host
    (e.g. `<bucket>.s3.<region>.amazonaws.com`) -- never all of `amazonaws.com`. It must **never be empty**: an empty list
    blocks every download, and the recordings are then failed after the re-queues and lost. Downloads are https only, at
    most 3 redirects (each to an allowed host), aborted past 300 MB (a 90-minute recording is about 50 MB).
  - [ ] **The recordings worker is running** on the queue host -- `supervisorctl status` shows it (deploy.sh warns when
    it finds no worker named `recordings`). Program block (as in `docker/queue/supervisord.conf`; adjust the path and
    user to the box):

    ```ini
    [program:queue-recordings]
    command=php /var/www/html/artisan queue:work recordings --queue=recordings --sleep=3 --tries=5 --timeout=600
    numprocs=1
    autostart=true
    autorestart=true
    user=www-data
    redirect_stderr=true
    stdout_logfile=/var/log/queue-recordings.log
    ```

    It works the `recordings` connection (`config/queue.php`: the default connection's backend -- the database queue in
    production -- with `retry_after` 900) and queue: 600-second job timeout, unique per recording for 30 minutes, up to 5
    tries; the reconciler re-queues one left at processing and fails it after 6 re-queues (its files purged, Daily's copy
    deleted). Docker: the file is bind-mounted, so `docker compose restart queue` picks it up. `queue:restart` in the
    deploy restarts it too. It needs outbound HTTPS to Daily's download host. With `QUEUE_CONNECTION=sync` the copy-in
    runs inline instead.
  - [ ] **The web user can write `storage/app/private/tmp/recording-downloads`** (the copy-in's temporary downloads):
    deploy.sh creates it in its private-storage block (owned by the web user, group-shared, `o-rwx`); check with
    `sudo -u <web user> touch storage/app/private/tmp/recording-downloads/x && sudo -u <web user> rm $_`.
  - Migration `2026_12_22_100003` adds one nullable column (`session_recordings.therapy_deleted_by`, no foreign key);
    safe to roll back with `--path=` (only "What we hold about you" reads it).
  - `recordings:sweep` runs **hourly, whatever `RECORDING_ENABLED` or `RECORDING_RECONCILE_ENABLED` say** (background,
    `withoutOverlapping(60)`, `onOneServer`): it deletes recordings past their due date (our copy and the provider's)
    unless an open complaint holds them, within `RECORDING_COMPLAINT_HOLD_MAX_DAYS`; re-runs the file delete for deleted
    rows whose files remain and for recently failed rows (the provider's copy left to the reconciler); and prunes copy-in
    temporary downloads older than an hour (each copy-in also prunes its own host's). Retention is a promise to the
    people recorded, so it has no kill switch; `RECORDING_RETENTION_DAYS` counts from when the recording was made.
  - **Rollback/first-run note:** the first sweep on an environment that already has recordings gives every recording
    without a due date `created_at + RECORDING_RETENTION_DAYS` and **deletes at once anything already past it** (unless a
    complaint holds it). Rolling the code back does not bring those back.
  - Playback streams through the app: `POST /recordings/{id}/play` (30/min) answers a signed link valid 5 minutes to
    `GET /recordings/{id}/stream` (signed **and** signed in, 120/min -- each Range request counts). Behind a proxy, the
    signed URL is checked against the request's full URL, so `APP_URL`/trusted proxies must give the browser's scheme
    and host (as for the existing email-verification links). An administrator plays only through an open report
    (`POST /administrator/reports/{report}/recordings/{id}/play`, logged as an admin content read) and only while
    `RECORDING_ADMIN_VIA_COMPLAINT_REVIEW` is on.
  - Participants delete with `DELETE /sessions/{id}/recordings` (20/min) -- a withdrawal, on the `urgent` queue; a
    suspended account may too (and withdraw), from the suspended page. Closing an account (and anonymising one)
    withdraws every recording the person was in. Under an open complaint, or while suspended, the deletion of anyone but
    an unaccused client is deferred until nothing holds the recording (the user's decision D4).
  - TT-3.4h: before a provider writes straight to our bucket (`RecordingArtifact::onDisk`), allow-list the disks an
    artifact may name -- the copy-in reads whatever disk it is given today.
- [ ] **Video against a real provider (SCRUM-317):** before launch, work through
  `documentation/operations/video-real-provider-checklist.md` on the provider being deployed.
- [ ] **Platform fee waivers (SCRUM-467):**
  - The deploy that brings `2026_12_12_100001` and `2026_12_12_100002` adds a foreign key to `counsellor_earnings` and
    `organization_invoice_lines`, which MySQL 8 does as a full table copy (writes blocked; measured ~12 s for 250,000
    rows combined) under maintenance mode. Before promoting to `main`, count them
    (`SELECT (SELECT COUNT(*) FROM counsellor_earnings) + (SELECT COUNT(*) FROM organization_invoice_lines);`) and
    make sure there is free disk for one more copy of each table.
  - `PAYMENTS_FEE_WAIVER_CHECKOUT_GRACE_MINUTES` (default 30): how long after a client starts checkout a payment still
    takes the waiver in force at the start, once that waiver has ended. Leave the default unless support sees genuine
    slow checkouts losing a waiver.
  - Rolling back SCRUM-467: roll back the code, not the migrations -- older code ignores the waiver table and columns.
    Dropping them loses which fees were waived and why (`fee_amount` stays 0): dump
    `platform_fee_waivers counsellor_earnings organization_invoice_lines` first, then on the **current** code
    (`php artisan down`) roll back `2026_12_12_100002`, `100001`, `100000` with `--path=` each, never a bare rollback.
    A waiver that any earning or invoice line refers to can't be deleted (restrict) -- end it instead.
- [ ] **Counsellor star foundation (SCRUM-470):**
  - The deploy that brings `2026_12_13_100000` adds two nullable columns (`source`, `award_key`) and two indexes to
    `stars` -- the unique `(starred_type, starred_id, award_key)` and the period-count
    `(starred_type, created_at, starred_id, source)` -- under maintenance mode. On MySQL 8.0.29+ the columns are
    instant; on older 8.0 they rebuild the table (online, but needs free disk for one more copy). The index builds are
    online at about 40 s per million rows (dev machine). Before promoting to `main`, check `SELECT VERSION();` and
    `SELECT COUNT(*) FROM stars;`.
  - `RECOGNITION_PER_MONTH` (default 5) and `RECOGNITION_STARS_COUNT_FROM` (default unset) don't need setting at
    release. The floor must be `YYYY-MM-DD` only; an invalid value is ignored with a warning in the log. After changing
    either, run `php artisan config:clear` and `php artisan queue:restart`.
  - Rolling back SCRUM-470: roll back the code, not the migration -- older code ignores the new columns. Rolling the
    migration back deletes every star's source and award key for good (new-rule stars become indistinguishable from
    legacy ones), so dump `stars` first, then on the **current** code roll back `2026_12_13_100000` with `--path=`,
    never a bare rollback.
- [ ] **Counsellor recognition backend (SCRUM-473):**
  - The deploy brings `2026_12_14_200000` (`counsellor_recognitions`), `2026_12_14_200001` (its events) and
    `2026_12_14_200002`, which re-applies the `requests.type` enum with `COUNSELLOR_RECOGNITION_REQUEST` (a table
    rebuild on `requests`, like every earlier enum addition -- check `SELECT COUNT(*) FROM requests;` first).
  - Rolling back SCRUM-473: prefer rolling back the code -- older code ignores the new tables and request type. Rolling
    the migrations back **deletes every featuring consent request** (`2026_12_14_200002`) and **every recognition and
    its history** (`2026_12_14_200000`/`..01`) for good, so dump `requests`, `counsellor_recognitions` and
    `counsellor_recognition_events` first, then roll back the three files together with `--path=` (newest first), never
    a bare rollback. Rolling back only `..200002` leaves approved recognitions with no consent (pending is cleared).
- [ ] **Per-counsellor commission-free periods (SCRUM-475):**
  - The deploy brings `2026_12_16_100000`, a new `platform_fee_waiver_events` table (empty, no data migrated -- periods
    created before it have no `created` event), and `2026_12_16_100001`, which adds append-only triggers to
    `counsellor_recognition_events`. Both create triggers (`pfwe_no_update/delete`, `cre_no_update/delete`), so
    `log_bin_trust_function_creators=1` must already be set on the database (as for the earlier audit tables); if the
    deploy fails on it, set the flag, `DROP TRIGGER IF EXISTS` the four, and re-run. No env vars.
  - Rolling back SCRUM-475: prefer rolling back the code -- older code ignores the events table, and the per-counsellor
    periods already made keep applying to fees (`PlatformFeePolicy` already honoured them); end any that shouldn't run
    on from the database (`ends_at = NOW(), ended_by_id = <a super admin id>`) before or after. Rolling the migration
    back **deletes the whole history of every period, including the reasons of deleted ones**, so dump
    `platform_fee_waiver_events` first, then roll back `2026_12_16_100001` and `2026_12_16_100000` with `--path=`
    (newest first), never a bare rollback (verified on MySQL 8: fresh + seed, rollback, migrate). Rolling back only
    `..100001` just drops the recognition-history triggers and loses nothing.
- [ ] **Billing-suspension history and required reasons (SCRUM-513):**
  - The deploy brings `2026_12_23_000000` (three nullable "last lift" columns and an index on `organizations`) and
    `2026_12_23_000001`, a new `organization_billing_suspension_events` table with append-only triggers
    (`obse_no_update/delete`). `log_bin_trust_function_creators=1` must already be set; if the deploy fails on it, set
    the flag, `DROP TRIGGER IF EXISTS` the two, and re-run. Migrate **before** the new code serves traffic: a failed
    retainer settlement now writes to the events table from the payment-status path. No env vars.
  - Behaviour: approving a refund request (`POST /api/requests/{id}`) now requires a `reason` (422 without it), and
    lifting an organisation's billing suspension requires one too. Admins on a stale bundle must reload.
  - Rolling back: prefer the code only -- older code ignores the new columns and table. Rolling the migrations back
    deletes the suspension/lift history, so dump `organization_billing_suspension_events` first, and roll back the
    code before the schema, never the other way round.
- [ ] **Ending organisation memberships and affiliations (SCRUM-519):**
  - The deploy brings `2026_12_24_000000_add_ending_to_organization_affiliations`: three nullable columns (`ended_at`,
    `ended_by_id` -- indexed, no foreign key -- and `end_reason`) on `organization_members` and
    `organization_counsellors`. Additive only, no data migrated, no triggers, no env vars.
  - The "your membership/affiliation has ended" notifications are **queued** (mail + database), so the queue worker
    must be running for the person to be told -- nothing reaches them, not even the notification center, until it is.
  - Rolling back SCRUM-519: roll back the code first (older code ignores the columns, and treats an ENDED row as not
    active, the same as today). Rolling the migration back loses who ended each row, when and why, so dump `ended_at`,
    `ended_by_id` and `end_reason` of both tables first, then on the **current** code run
    `php artisan migrate:rollback --path=database/migrations/2026_12_24_000000_add_ending_to_organization_affiliations.php`,
    never a bare rollback.
- [ ] **Organisation revenue share split (SCRUM-542, P8-2):**
  - The deploy brings `2026_12_29_000000` (adds `organization_share_amount` and a nullable, indexed
    `revenue_share_organization_id` to `counsellor_earnings`, then its foreign key with foreign key checks off, which
    MySQL 8 adds in place -- **online, no maintenance mode**; the index build still reads the whole table, so check
    `SELECT COUNT(*) FROM counsellor_earnings;` and free disk first), `000001` (`organization_earnings`) and `000002`
    (`organization_earning_status_histories`), both new tables.
  - Reconciliation (run after enabling, and any time the numbers look off -- both must return no rows):
    `SELECT id FROM counsellor_earnings WHERE gross_amount <> fee_amount + organization_share_amount + net_amount;`
    and
    `SELECT ce.id FROM counsellor_earnings ce LEFT JOIN organization_earnings oe ON oe.counsellor_earning_id = ce.id WHERE ce.organization_share_amount > 0 AND (oe.id IS NULL OR oe.amount <> ce.organization_share_amount OR oe.organization_id <> ce.revenue_share_organization_id);`
    An `ERROR` log line "Cannot take an organisation revenue share" also needs manual reconciliation.
  - `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` (default `false`): leave it off until **both** SCRUM-543 (P8-3,
    reversing an organisation's share on a refund -- see below) is live **and** P8-5's organisation payouts claim
    shares through `OrganizationEarning::whereNotBeingRefunded()` and leave out shares whose counsellor earning is
    REVERSED. Without P8-3 a refunded payment's share stays owed to the organisation; without P8-5's filter a share
    whose refund is still in progress could be paid out (P8-3 can then only flag it).
    When it goes on: `php artisan config:clear` (or `config:cache`) and `php artisan queue:restart`, since earnings are
    generated by the webhook job. It affects earnings generated from then on only.
  - Rolling back SCRUM-542: set the flag to `false` first (no new shares), then roll back the code -- older code ignores
    the new columns and tables, but its payouts still sum `net_amount`, which is already net of any share taken, so
    counsellors are not paid the organisation's part. Never roll back the migrations while any `organization_earnings`
    row exists: that deletes what the organisations are owed and which earnings were split. If it must be done, dump
    `organization_earnings organization_earning_status_histories counsellor_earnings` first and roll back each file
    with `--path=`, newest first, never a bare rollback.
- [ ] **Refunds reverse organisation earnings (SCRUM-543, P8-3):** code only -- no migration, no env var. Every successful
  refund now also moves the payment's PENDING `organization_earnings` to REVERSED (history source
  `REFUND_RECONCILIATION`) in the same locked transaction as its counsellor earnings; a PROCESSING/PAID_OUT one is
  flagged once (a history row, status unchanged) and the organisation's owners and admins
  (`OrganizationShareRefundedAfterPayoutNotification`, database + mail, always sent) and 2 platform admins
  (`RefundedEarningNeedsManualReviewNotification`) are told. Restart the queue workers after deploying
  (`php artisan queue:restart`) so the webhook jobs run the new code. A refunded payment's share must never stay
  PENDING -- after deploying, this should return no rows:
  `SELECT oe.id FROM organization_earnings oe JOIN refunds r ON r.transaction_id = oe.transaction_id AND r.status = 'SUCCESS' WHERE oe.status = 'PENDING';`
  (any rows are shares from refunds that succeeded before this deploy while the flag was on: reverse them by hand, with a
  history row). Rolling back is code-only; shares already REVERSED stay so (correctly).
- [ ] **Organisation payout accounts (SCRUM-544, P8-4):**
  - The deploy brings `2026_12_30_000000` (`organization_payout_accounts`) and `2026_12_30_000001`
    (`organization_payout_account_events`, append-only with triggers `opae_no_update`/`opae_no_delete` -- MySQL with
    binary logging needs `log_bin_trust_function_creators=1`, as for the other append-only tables). Both are new tables:
    **online-safe (no locks on existing tables)**; `deploy.sh` still puts the site in maintenance mode for the deploy as
    usual.
  - If the deploy fails with error 1419 (creating the triggers without the flag): `SET PERSIST
    log_bin_trust_function_creators=1;` as root, then re-run `php artisan migrate --force` (the migration skips the table
    it already created and re-creates the triggers).
  - `PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS` (default `72`, **never less than 24** -- lower values are raised to
    24): hours after a platform admin approves an account (first or changed) before organisation payouts (P8-5) may use it.
  - Rate limits (in code, no env): an organisation's account can be submitted at most **5 times an hour**, and each person
    can resolve at most **30 accounts a day** with Paystack, counsellor payout destinations and organisation accounts
    together (`payments.account_resolves_per_day`). Both use the default cache store; a refusal says to try later.
  - Everything is behind `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED`: with it off, the routes are a 404 and owners
    aren't asked for bank details. Turning it on also asks owners for accounts -- the platform team must then review them
    on `/administrator/payouts`.
  - `tax_identification_number` is encrypted with `APP_KEY`: rotating the key without `APP_PREVIOUS_KEYS` makes stored
    tax numbers unreadable.
  - Rolling back SCRUM-544: set the flag to `false` first, then roll back the code (older code ignores the tables).
    Never roll the migrations back while an account exists unless you mean to lose the accounts and their audit trail:
    dump `organization_payout_accounts organization_payout_account_events` first. `php artisan migrate:rollback
    --path=...` (each file, newest first, never a bare rollback) only works while these two are in the **last migration
    batch**; once a later deploy has migrated, drop them by hand instead -- `DROP TRIGGER IF EXISTS opae_no_update; DROP
    TRIGGER IF EXISTS opae_no_delete; DROP TABLE organization_payout_account_events; DROP TABLE
    organization_payout_accounts;` -- and delete their two rows from `migrations`.
- [ ] **Organisation payouts (SCRUM-545, P8-5):**
  - **`PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` stays `false` in production until SCRUM-553.** This ticket is the last
    piece the earlier entries waited for (payouts claim through `OrganizationEarning::whereNotBeingRefunded()` and leave
    out shares whose counsellor earning is REVERSED), but the flag must not be turned on before SCRUM-553 says so.
  - The deploy brings `2026_12_31_000000` (`organization_payouts`) and `000001` (`organization_payout_status_histories`),
    both new tables, and `000002`, which adds a nullable, indexed `organization_payout_id` to `organization_earnings`,
    then its foreign key with foreign key checks off (every value is NULL), the way SCRUM-542 added its key -- MySQL 8
    adds it in place, **online, no maintenance mode** (the index build still reads the table: check
    `SELECT COUNT(*) FROM organization_earnings;`, which is empty while the flag has never been on). No triggers.
  - Restart the queue workers after deploying (`php artisan queue:restart`): the Paystack webhook job now routes
    `transfer.*` events by reference (`org_payout_` -> organisation payouts), and the new `ProcessOrganizationPayoutJob`
    sends the transfers (retried after 30 s, then 2 minutes). The counsellor payout job was refactored onto the shared
    `SendPaystackTransferAction`; its only changes are listed in the decision log (SCRUM-545). **New for both kinds of
    payout:** a `transfer.*` webhook whose `amount` or `currency` isn't the payout's is not recorded -- the job fails, the
    failed-job alert fires, and the payout is left as it was for a manual check at Paystack.
  - Money checks once the flag is on (each should return no rows): a share PROCESSING without a payout in flight --
    `SELECT oe.id FROM organization_earnings oe LEFT JOIN organization_payouts op ON op.id = oe.organization_payout_id WHERE oe.status = 'PROCESSING' AND (op.id IS NULL OR op.status NOT IN ('PENDING','PROCESSING'));`
    -- and a payout whose amount isn't the sum of its shares --
    `SELECT op.id FROM organization_payouts op JOIN organization_earnings oe ON oe.organization_payout_id = op.id WHERE op.status IN ('PENDING','PROCESSING','SUCCEEDED') AND oe.status IN ('PROCESSING','PAID_OUT') GROUP BY op.id, op.amount HAVING SUM(oe.amount) <> op.amount;`
    A payout left PENDING with `send_attempted_at` set (a failed job and its alert) needs a manual look at Paystack by
    its `reference`, never a new payout. A PENDING payout whose `send_attempted_at` IS NULL never reached Paystack and
    is safe to re-run: `php artisan queue:failed` to find the job's UUID, then `php artisan queue:retry <uuid>` (it
    re-checks every hold, the account and refunds before sending, under the same reference). Failed jobs are kept only 30 days
    (SCRUM-584, `prune-failed-jobs`): retry within that time, or re-dispatch the payout once it has been pruned.
  - Rolling back SCRUM-545: set the flag to `false` first. From then on the job sends nothing: a payout still queued
    that never reached Paystack is recorded FAILED ("Not sent: organisation payouts are switched off."), its shares go
    back to PENDING (REVERSED if refunded) and the owners and admins are told; one that may already have reached
    Paystack is only looked up, never sent again. The webhook is never gated, so payouts already PROCESSING still
    settle. Wait until no `organization_payouts` row is PENDING or PROCESSING, then roll back the code. Older code
    ignores the tables, but its webhook job would send an `org_payout_` event to the counsellor payouts (no match,
    ignored), so a payout still in flight would never settle.
    Never roll the migrations back while any `organization_payouts` row exists unless you mean to lose the record of what
    was paid: dump `organization_payouts organization_payout_status_histories organization_earnings
    organization_earning_status_histories` first. `php artisan migrate:rollback --path=...` (each file, newest first:
    `000002`, `000001`, `000000`; never a bare rollback) only works while they are in the **last migration batch**; once a
    later deploy has migrated, undo them by hand instead, in this order --
    `ALTER TABLE organization_earnings DROP FOREIGN KEY organization_earnings_organization_payout_id_foreign;`
    `ALTER TABLE organization_earnings DROP INDEX organization_earnings_organization_payout_id_index;`
    `ALTER TABLE organization_earnings DROP COLUMN organization_payout_id;`
    `DROP TABLE organization_payout_status_histories; DROP TABLE organization_payouts;` -- and delete their three rows
    from `migrations`.
- [ ] **Organisation identity hardening (SCRUM-553):** the last item `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` waits for.
  - The deploy brings three migrations. **All three must have run before the flag goes on.**
    - `2027_01_01_000001`: `organization_admin_events`, with the append-only triggers `oade_no_update` and
      `oade_no_delete`.
    - `2027_01_01_000002`: a nullable `recipient_fingerprint` column on `organization_payout_accounts` and
      `counsellor_payout_accounts`. Each column is an INSTANT add, then a secondary index built in place, in separate
      statements. Online.
    - `2027_01_01_000003`: `organization_contact_email_events`, with the triggers `ocee_no_update` and
      `ocee_no_delete`, plus BEFORE INSERT triggers `oade_created_at` and `ocee_created_at` that date both tables by
      the database clock. The triggers use `UTC_TIMESTAMP()`, so they **assume `APP_TIMEZONE=UTC`** (the default).
      Don't change the app timezone without revisiting them.
    - Creating the triggers needs `log_bin_trust_function_creators=1`, as for the other append-only tables. On error
      1419, set it and re-run `php artisan migrate --force`. Every migration skips what it has already created.
  - Restart the queue workers (`php artisan queue:restart`). The new notifications are queued.
  - **After deploying, fill the fingerprints for existing payout destinations.** Run this on the production host, with
    the production `APP_KEY` and the **live** Paystack secret key that created the recipients (a test key can't see
    them):
    1. Run `php artisan payouts:backfill-recipient-fingerprints --dry-run`. It shows how many rows each table has
       left to fill.
    2. Run `php artisan payouts:backfill-recipient-fingerprints`. It asks Paystack once per row, 200 ms apart, and
       backs off and retries on a 429.
    3. Read the last line. It exits non-zero if any row was skipped, still throttled, or has no recipient code. Run it
       again later until it exits 0, or until only no-recipient rows remain (those never fill).

    The command is safe to stop and re-run, never changes `updated_at`, and never stores or logs the account details.
    Until a row is filled, the admin review can only match it on Paystack's recipient code.
  - **Rotating `APP_KEY`** changes every fingerprint, because the hash key is derived from it. Straight after a
    rotation, run `php artisan payouts:backfill-recipient-fingerprints --refresh` so old and new rows match again.
  - Code-only changes:
    - Only an owner can change an organisation's legal name or registration number.
    - The payout account goes back to review after an identity change, after an owner or admin is removed or demoted,
      or after one deletes their account. It can't be changed, or approved, for 72 hours after a removal or demotion,
      nor approved when one happened after it was submitted.
    - Contact email changes are recorded and announced.
    - Two platform admins who don't help run the organisation are emailed when an organisation payout fails. This
      includes "account changed" refusals, but not holds or refunds.
  - Rolling back: set the flag to `false` first, then roll back the code; older code ignores the new tables and
    column. Dump `organization_admin_events organization_contact_email_events` before rolling back migrations
    (`--path=`, newest first). Rolling back `000003` drops `oade_created_at` too.
- [ ] **Session end confirmations on the page (SCRUM-539):** code only, no migration and no env var. A session ended by one
  side waits in `HELD_CONFIRMATION` for the other side to confirm. Nothing closes one, and until now nobody was offered to
  confirm it once its end time had passed.
  - From this deploy, the therapy and group pages offer "End session for you" to the other side for any such session that
    ended **within the last 7 days**. Confirming it marks it held, which bills it and awards its star. Older ones stay as
    they are.
  - Before deploying, see how many of each there are:
    `SELECT SUM(end_time >= UTC_TIMESTAMP() - INTERVAL 7 DAY) AS offered_to_confirm, SUM(end_time < UTC_TIMESTAMP() - INTERVAL 7 DAY) AS left_as_they_are FROM sessions WHERE status = 'HELD_CONFIRMATION' AND deleted_at IS NULL;`
  - If the first number is more than expected, the counsellors and clients concerned may get "End session for you" for a
    session they've forgotten. Decide whether to close those by hand (as held or failed, with care: held bills) before
    deploying.
  - **Superseded in part by SCRUM-558:** from that deploy, a session still waiting is also confirmed automatically
    72 hours after its end was asked for (or reviewed by an administrator). See its entry below before deploying either.
- [ ] **Sessions confirm their end automatically (SCRUM-558, M4):** two migrations,
  `2026_12_31_100000_add_end_confirmation_columns_to_sessions_table.php` (three nullable timestamp columns and an index on
  `sessions` -- an online, in-place change on MySQL 8) and `2026_12_31_100001_create_session_end_reviews_table.php` (a
  new table). One new hourly schedule, `auto-confirm-session-ends` (at :17).
  - **What it does.** A session waiting for its end to be confirmed (`HELD_CONFIRMATION`) is confirmed by the platform
    72 hours after the end was asked for: it becomes held, which **bills it** (an organisation retainer's invoice line,
    in the month of confirmation) and awards its star when both sides took part. One reminder goes out 24 hours before.
    A session whose counsellor is suspended, whose minor client or member is paused for a missing guardian, or whose
    asker (or every possible confirmer) has closed their account, goes to an administrator's review instead -- never
    billed by the platform.
  - **Env vars** (all optional; `config/limits.php`): `SESSION_END_AUTO_CONFIRM_ENABLED` (default `true`),
    `SESSION_END_AUTO_CONFIRM_HOURS` (72), `SESSION_END_REMINDER_HOURS` (24), `SESSION_END_BACKLOG_DAYS` (7).
    - **How a change takes effect.** On the EC2 deploy: edit `.env`, then `php artisan config:clear` (or `config:cache`)
      and `php artisan queue:restart`. The scheduler reads config on each run, but queued notifications use the
      worker's. With the production image: change the environment and redeploy the `scheduler` and `worker` roles.
  - **The first run after deploy.** Sessions already waiting have no request time. One that ended within the backlog
    days gets a fresh 72-hour window from the first run, and its people are told the deadline. Older ones go to review
    (`backlog`), which emails every uninvolved administrator, one email per session. Count them before deploying:
    `SELECT SUM(end_time >= UTC_TIMESTAMP() - INTERVAL 7 DAY) AS fresh_window, SUM(end_time < UTC_TIMESTAMP() - INTERVAL 7 DAY) AS to_review FROM sessions WHERE status = 'HELD_CONFIRMATION' AND deleted_at IS NULL AND is_help_chat = 0;`
    If `to_review` is large, deploy with `SESSION_END_AUTO_CONFIRM_ENABLED=false` and close the old ones by hand first.
  - **Switching it off and on again.** While it is off, the sweep only records when it was first seen off
    (`platform_settings` key `SESSION_END_AUTO_CONFIRM_PAUSED_AT`). On the first run after switching back on, every
    waiting session whose window lapsed (or was within its reminder time) starts a fresh full window instead of all
    being confirmed and billed at once, and the marker is removed. Deleting that row by hand before re-enabling skips
    the fresh window: don't.
  - **The scheduler store.** The schedule uses `withoutOverlapping(30)->onOneServer()`. As for every schedule,
    `SCHEDULER_CACHE_STORE` must be the shared `scheduler_database` store when more than one scheduler can run.
  - **After deploying:** `php artisan queue:restart` (new notification classes).
  - **M5 (disputes and the review queue):** code only, no further migration. One more optional env var,
    `SESSION_END_REVIEW_NOTE_RETENTION_DAYS` (default 365, at least 30), and a daily schedule,
    `prune-session-end-review-notes` (03:25), which clears a closed review's words and who raised them. Admins decide
    open reviews under Requests to resolve, "Sessions awaiting a decision".
    - **New routes:** `POST /api/sessions/{sessionId}/end-dispute` (`api.sessions.end_dispute`, 5 per 10 minutes per
      person), and in the admin area `GET /administrator/session-end-reviews`, `GET .../{review}` and
      `POST .../{review}/decision` (`administrator.session_end_reviews*`). Nothing to configure.
    - **Email volume:** every dispute (and every session the sweep sends to review) emails each uninvolved
      administrator once -- one email per review per administrator, no digest.
    - **While a review is open the session's end is frozen:** nobody confirms, abandons or restarts it, administrators
      included -- the session's "Close session" action is refused with a pointer to the queue. A session that stops
      waiting some other way, or is deleted, closes its review undecided (`superseded`).
    - **Encrypted columns:** `session_end_reviews.note` and `decision_reason` are encrypted with `APP_KEY`. The usual
      rule applies: never change `APP_KEY` without moving the old one to `APP_PREVIOUS_KEYS`, or those become unreadable
      (the review page fails to open).
  - **Missed-marker caveat (the switch):** the "it was off" marker is written by an hourly run that sees the switch
    off. Off for less than an hour, or with the scheduler down the whole time, leaves no marker -- lapsed sessions are
    then confirmed (and billed) on the next run. To pause for a short window, leave it off for over an hour, or check
    `SELECT * FROM platform_settings WHERE `key` = 'SESSION_END_AUTO_CONFIRM_PAUSED_AT';` before re-enabling. With
    servers that disagree about the switch, the one running the scheduler decides.
  - **Rollback.** First set `SESSION_END_AUTO_CONFIRM_ENABLED=false` and clear config, then roll back the code. Older
    code ignores the new columns and table. Roll back the migrations (newest first, `--path=`) only after dumping
    `session_end_reviews` -- the dump's `note` and `decision_reason` are ciphertext, so keep the `APP_KEY` that wrote
    them with it.
    - Roll back M4 and M5 together. Rolling back only M5 leaves the M4 sweep sending sessions to a review nobody can
      open or decide. If only M5 must go, keep the switch off, and before re-enabling it under M4 alone, close by hand
      the sessions whose open review would otherwise stay stuck (`SELECT session_id FROM session_end_reviews WHERE
      status = 'open';`).
    - Nothing in the code reverses an automatic confirmation: an invoice line it recorded stays on the organisation's
      invoice. Correct one by hand if needed, before the invoice settles.
- [ ] **Session undo guards and the revenue-share cooldown (SCRUM-556 / SCRUM-551):** code only -- no migration, no new
  scheduled job.
  - Participants can no longer abandon a session waiting for its end to be confirmed, or a running one past its end
    time, and can no longer "start" one again from `HELD_CONFIRMATION`, `FAILED` or `ABANDONED` (422). Administrators
    still can, and close a stuck session (for example a 1:1 whose counsellor was suspended mid-way) from the session's
    "Actions" -> "Close session" on the therapy page. Ending or deleting a therapy or group is refused for
    non-admins while one of its sessions waits for its end to be confirmed or runs past its end time. Nothing to
    migrate.
  - `ORG_REVENUE_SHARE_REJECTION_COOLDOWN_DAYS` (default `14`, `0` turns it off): after a counsellor turns down
    (rejects) terms carrying a revenue share that an organisation offered, that organisation can't offer them a share
    again for this many days. It applies straight away to rejections already on record within the configured number of days (default 14). Run
    `php artisan config:clear` (or `config:cache`) after changing it.
  - Rolling back is code-only.
- [ ] **Stuck refund alerts (SCRUM-549):**
  - Two migrations, both online-safe: `2027_01_01_000004` adds a nullable `stuck_alerted_at` timestamp to `refunds`
    (an INSTANT add on MySQL 8); `2027_01_01_000005` re-applies `refund_status_histories.source`'s enum list with the new
    `STUCK_LOOKUP` value (MySQL/MariaDB only; a metadata-only change when a value is appended at the end).
  - `PAYMENTS_STUCK_REFUND_ALERT_AFTER_DAYS` (default `3`, at least `1`): a refund still `PENDING` or `PROCESSING` this many
    days after it was approved is looked up with Paystack (only when Paystack returned a refund id for it) and a
    final answer is recorded; one still unsettled is emailed and shown in the notification center to every platform
    admin not involved in the payment (not its requester/payer, a counsellor whose earning it holds, or an admin of the
    organisation that financed it), **once per refund**. Run `php artisan config:clear` (or `config:cache`) after
    changing it.
  - The scheduler runs `payments:alert-stuck-refunds` daily at 07:00 (`onOneServer`, `withoutOverlapping(30)`, in the
    background), so the scheduler container must be running. It can also be run by hand. Restart the queue workers
    (`php artisan queue:restart`) so the new notification is sent with the new code.
  - **The first run alerts every refund already stuck past the threshold**, one alert each. Before deploying, check how many
    that will be: `SELECT COUNT(*) FROM refunds WHERE status IN ('PENDING','PROCESSING') AND created_at <= NOW() - INTERVAL 3 DAY;`
    -- **change `3` to the `PAYMENTS_STUCK_REFUND_ALERT_AFTER_DAYS` you set**, or the count won't match what the first run
    alerts.
  - Rolling back is code-only. The column and the enum value can stay (older code ignores them); rolling back `000004`
    loses which refunds were already alerted, so they would be alerted again.
- [ ] **Price hold and automatic refunds on a price change (SCRUM-612):**
  - One migration, `2027_01_08_000001`: two nullable columns on `transactions` -- `price_snapshot` (JSON) and
    `authorization_url` (TEXT) -- and the new `PRICE_CHANGED` value re-applied to the native enum lists of
    `transactions.status` and `transaction_status_histories.status` (appended at the end: metadata-only). On MySQL
    **8.0.29+** the column adds are INSTANT; on older versions MySQL rebuilds `transactions` (online, `ALGORITHM=INPLACE`,
    reads and writes continue, but it takes time and disk on a large table -- check its size first).
  - `PAYMENTS_PRICE_CHANGE_REFUNDS_PER_DAY` (default `2`, at least `1`) and `PAYMENTS_PRICE_CHANGE_REFUNDS_PER_DAY_TOTAL`
    (default `5`, at least `1`) cap how many automatic price-change refunds one payer may have in 24 hours. The first is
    per thing paid for, the second across everything. Past either, starting a payment is refused for the rest of the
    24 hours. Only refunds the payer could have caused count: their own card payments for something whose price they
    may change themselves (its creator, or an overseeing administrator). Members refunded because of someone else's
    change, and organisation charges, never count. Run `php artisan config:clear` (or `config:cache`) after changing
    either.
  - Behaviour:
    - A pending payment holds the price for an hour from the payer's **first** attempt at it in the last 6 hours
      (restarting doesn't extend it). An organisation's card charge always holds its own hour.
    - Starting a personal checkout again within 15 minutes reopens the same one (its Paystack link is kept). If it can't
      be reopened (older, no link, or the price has changed), it is marked `ABANDONED` and a new one starts.
    - A payment that comes back successful after the price changed is recorded `PRICE_CHANGED`, grants nothing, and is
      **refunded in full automatically**: a `refunds` row with no request (`request_id` NULL), processed by
      `ProcessRefundJob` like an approved one. This covers the webhook, the verify callback, the reconcile sweep and an
      organisation's card charge.
    - The payer is emailed and notified in-app. For an organisation's charge, its admins are told when the refund
      completes or fails.
    - Payments started before this deploy have no snapshot and are never refunded this way.
  - Restart the queue workers (`php artisan queue:restart`) so webhook jobs run the new code.
  - [ ] **Before release, check that Paystack accepts a reopened checkout link**, in Paystack's test mode on the testing
    server with simulated payments off:
    1. Start a checkout for a paid therapy, close the Paystack page without paying.
    2. Within 15 minutes, start the payment again. The same link should open.
    3. Pay with a test card. The payment should show as paid and unlock the therapy.

    If Paystack refuses the reopened link, the payer isn't stuck for long: after 15 minutes
    (`InitiatePaystackChargeAction::REOPEN_CHECKOUT_MINUTES`) a new checkout starts in its place. Lower that constant
    (or set it to `0` to turn reopening off) before release if the check fails.
  - **What to watch:** these refunds go through the existing alerts:
    - a refund Paystack refuses alerts two platform admins (`RefundExecutionFailedNotification`), plus the organisation's
      admins for an organisation charge;
    - a refund stuck past `PAYMENTS_STUCK_REFUND_ALERT_AFTER_DAYS` is alerted by the daily sweep;
    - a failed `ProcessRefundJob` alerts like any failed job.

    To list them:
    `SELECT t.id, t.reference, t.amount, t.currency, t.organization_id, r.id AS refund_id, r.status AS refund_status FROM transactions t LEFT JOIN refunds r ON r.transaction_id = t.id WHERE t.status = 'PRICE_CHANGED';`

    A real payment that lands as `PRICE_CHANGED` while `PAYMENTS_SIMULATED` is on can't be refunded until the switch is
    off (the real Paystack client refuses every call then). Its refund stays `PENDING`, the job fails and alerts, and the
    stuck sweep alerts again. Once the switch is off, retry the failed job (`php artisan queue:retry`) or refund it from
    the Paystack dashboard.
  - **Rolling back (deploying code from before SCRUM-612).** Older code doesn't know `PRICE_CHANGED` is final: a later
    success for the same reference (a reopened return link, a reconcile) would turn it into a paid payment while its
    refund goes ahead. Do these **before** deploying the older code:
    1. List the automatic refunds not completed:
       `SELECT r.id, r.transaction_id, r.status, t.organization_id FROM refunds r JOIN transactions t ON t.id = r.transaction_id WHERE t.status = 'PRICE_CHANGED' AND r.status IN ('PENDING','PROCESSING','FAILED');`
       - For `PENDING`/`PROCESSING` ones, prefer to wait until they settle. If you can't wait, know what the older code
         does when each one completes: it revokes the "session held" stars of the 1:1 therapy's sessions (the current
         code skips that for a payment that was never accepted), and an organisation member gets the refund success or
         failure email with the amount (the organisation's terms).
       - `FAILED` ones are money still owed back. Handle each by hand, as for any failed refund: check it in the Paystack
         dashboard and refund it there.
    2. Stop anything that records payment outcomes while the next step runs. Put the site in maintenance mode
       (`php artisan down`), which also holds Paystack's webhooks (Paystack retries them), and stop the queue workers and
       the scheduler. Alternatively, run step 3 again straight after the deploy, to catch a row refused in between. Then
       mark the rows as failed payments, with a history row recorded the way the app records one. Older code treats
       FAILED as final, and the refund still completes (refunds don't depend on the payment's status). Also clear the
       kept checkout links, which older code never uses:
       ```sql
       START TRANSACTION;
       INSERT INTO transaction_status_histories (transaction_id, status, source, message, created_at, updated_at)
         SELECT id, 'FAILED', 'RECONCILE', 'Rollback of SCRUM-612: was PRICE_CHANGED (paid after the price changed; refunded automatically).', NOW(), NOW()
         FROM transactions WHERE status = 'PRICE_CHANGED';
       UPDATE transactions SET status = 'FAILED', updated_at = NOW() WHERE status = 'PRICE_CHANGED';
       UPDATE transactions SET authorization_url = NULL WHERE authorization_url IS NOT NULL;
       COMMIT;
       ```
    3. Deploy the older code, then bring the site back up (`php artisan up`) and restart the workers and the scheduler.
       The columns and the enum value can stay; older code ignores them. **Don't run `migrate:rollback` for
       `2027_01_08_000001`.** It drops `price_snapshot`, so payments still pending lose their snapshot and are accepted
       at whatever the price is by then if this code is deployed again. Its `down()` keeps the enum value on purpose.
- [ ] **Group payments go wholly to the counsellors; organisations pay a group's listed price (SCRUM-594/595):**
  - Two migrations, both additive:
    - `2027_01_09_000001`: `group_therapies.accepts_sponsored_members` (boolean) and `sponsored_members_decided_at`
      (timestamp), both nullable. INSTANT on MySQL 8; no backfill. Every existing group reads as "not chosen", which
      counts as **not accepting** organisation-sponsored members.
    - `2027_01_09_000002`: `organization_member_billing_configs.group_place_cap_amount` (minor units) and
      `group_place_cap_currency`, both nullable; and the new `ALREADY_PAID` value re-applied to the native enum lists
      of `transactions.status` and `transaction_status_histories.status` (appended: metadata-only; on MySQL before
      8.0.29 the enum change may rebuild `transactions` -- check its size, as for `2027_01_08_000001`).
  - **What changes for organisations on deploy** (while `ORGANIZATIONS_ENABLED` is on; off, nothing is covered anyway):
    - A member of a group is covered (retainer or pay-per-use) only if **all** of these hold: the group's creator
      accepted organisation-sponsored members; the member's billing includes group therapy; the member didn't create
      the group themselves; and the organisation has set a **group place cap** (Members -> billing -> "Most paid for a
      group place") at or above the place's price, in the group's currency.
    - **No existing billing config has a cap**, so after the deploy no organisation covers any group until its admins
      set one. No existing group has the creator's choice either. Both must happen before group cover resumes.
    - What those members see until then: on the group's page, no "covered by your organisation's plan" and no "Paid by
      <organisation>" choice. A strictly gated paid group asks them to pay. Where the reason is the cap or their own
      group, the Payment section says so ("...hasn't set how much it pays for a group place yet..." / "...above what
      your organisation pays..." / "...groups you created..."); an unchosen group shows "Not chosen yet, so not
      accepted". No retainer invoice line is written for them.
    - **Whom to warn** -- paid, running groups with a member whose organisation has group therapy included (run before
      deploying and send the list to those organisations' admins and the groups' creators):

      ```sql
      SELECT g.id AS group_id, g.name, gu.user_id, om.organization_id
      FROM group_therapies g
      JOIN group_therapy_user gu ON gu.group_therapy_id = g.id AND gu.left_at IS NULL
      JOIN organization_members om ON om.user_id = gu.user_id AND om.status = 'ACTIVE'
      JOIN organization_member_billing_configs c ON c.organization_member_id = om.id
        AND c.include_group_therapies = 1
        AND c.effective_from = (SELECT MAX(c2.effective_from) FROM organization_member_billing_configs c2
                                WHERE c2.organization_member_id = om.id AND c2.effective_from <= NOW())
      WHERE g.payment_type = 'PAID' AND g.status <> 'ENDED' AND g.deleted_at IS NULL
      ORDER BY g.id;
      ```
  - **Before deploying, on each server, run the one-off report and keep its output:**
    `php artisan group-payments:report-unallocated | tee group-unallocated-$(date +%F).txt`. It is read-only. It lists
    every successful group payment whose amount wasn't all recorded as counsellor earnings still standing (the old
    "percentage for the counsellors", or an old label-only "organisation pays" that made no earnings), with the
    unallocated amount in minor units and totals by currency. It exits 1 while a real (not simulated), un-refunded
    payment is listed. No real money has moved on any server (the product owner, 2027-01-01); if a real amount ever
    shows up, what to do with it is a product decision -- the command changes nothing. Never from `deploy.sh` or the
    scheduler.
  - Old groups' `payment_data` keep their `shareEqually` / `sharePercentage` keys; nothing reads them any more.
  - **Rolling back** (deploying code from before SCRUM-594):
    1. **Never `migrate:rollback` `2027_01_09_000001` or `2027_01_09_000002`.** The first erases every creator's
       one-off choice (which can't be made again -- it is once only); the second every organisation's group place cap.
       Both enum values stay on purpose (rows may hold `ALREADY_PAID`). Older code ignores the columns.
    2. Older code validates a paid group's edit against its `sharePercentage` (40-100%, or at least 70% for a client's
       group), which groups created by this code don't have. Backfill it before the older code serves requests:

       ```sql
       UPDATE group_therapies
       SET payment_data = JSON_SET(payment_data, '$.sharePercentage', 100)
       WHERE payment_type = 'PAID' AND payment_data IS NOT NULL
         AND NOT JSON_CONTAINS_PATH(payment_data, 'one', '$.sharePercentage');
       ```
       (100% to the counsellors -- what this code did, so nothing older code pays out changes meaning.)
    3. Older code doesn't know `ALREADY_PAID` is final: mark those rows FAILED with a RECONCILE history row the way the
       SCRUM-612 rollback does for `PRICE_CHANGED` (same SQL with `'ALREADY_PAID'`), after their automatic refunds
       have completed. Since SCRUM-619 this covers any place (a group place, a one-to-one therapy or session), not only
       group places.
    4. Earnings and invoice lines made while this was deployed stay as recorded: a group payment made then is wholly the
       counsellors', and an organisation charge or line for a group place was the listed price.
- [ ] **Terms of service and agreeing to them (SCRUM-586):**
  - **Migrations:** `2027_01_01_180000_create_terms_acceptances_table` (new table; nothing existing changes) and
    `2027_01_01_180001_add_append_only_triggers_to_terms_acceptances_table` (BEFORE UPDATE/DELETE triggers -- on MySQL
    with binary logging, the migrating user needs `log_bin_trust_function_creators=1`, as for the other append-only
    tables).
  - **Every existing account is asked once.** From the first request after this deploys, every signed-in person --
    administrators included -- is sent to "We've published our Terms of service" and can't use the app until they tick
    the box and agree. Until then they can still read the terms and the privacy policy, sign out, open help and support
    and its "Contact us" form, use urgent help ("I need help now" is never held back), download a copy of their data or
    close their account, and -- a counsellor on call -- keep answering urgent help. A JSON call answers 403
    `terms_not_accepted`, and the page moves to the question. Tell people before it ships if that matters.
  - **The text is a draft.** The page keeps its "not yet reviewed by a lawyer" notice and its "[To be completed after
    legal review: ...]" placeholders until SCRUM-364's lawyer has approved it. Go live with it only if the user accepts
    that.
  - **When the lawyer approves new text (or any change that matters):** in one commit, change `lang/en/legal.php`
    (`legal.terms.*`), remove the draft notice and the placeholders once approved, and set `config/legal.php`:
    `terms_version` to a new value (e.g. `'2'`) and `terms_effective` to the date it takes effect. On deploy, everyone
    who agreed to another version is asked again (the page says "We've updated"). Don't bump the version for a typo or
    a rewording that changes nothing: that would ask everyone again for nothing. The version is in code, not in `.env`,
    on purpose -- it names the text that ships with it.
  - **Numbers on the page** (verification months, platform fee, price hold, automatic end confirmation, closed-account
    erasure days, minimum payouts) are read from config and the platform settings on each request, so they follow
    whatever the server is set to.
  - **Rolling back** (deploying code from before SCRUM-586): nothing to do. Older code ignores `terms_acceptances`; keep
    the table (it is the record of who agreed to what), and the next deploy of this code asks only people who never
    agreed.
- [ ] **A retainer covers one-to-one therapy only; group places per use only (SCRUM-616):**
  - **What changes on deploy** (while `ORGANIZATIONS_ENABLED` is on): no organisation's retainer covers a group place
    automatically any more -- not the payment gate, not the "Paid by" badge, and no retainer invoice line is written for
    a group session. One-to-one therapy with the organisation's counsellors is unchanged.
  - **Retainer members can still have their organisation pay for a group place, per use** (the product owner's decision
    A): where their billing includes group therapy and has a group place cap, the member chooses "Paid by
    <organisation>" at each payment; the group's listed price (within the cap) is charged to the organisation's card on
    file. Existing retainer configs keep their group setting and cap, which now mean exactly that (no data change) -- so
    an organisation with group therapy on but **no card on file** offers nothing. Members -> Edit billing explains it for
    a retainer.
    - **Tell those organisations:** an existing retainer config with group therapy on **and a cap** now lets its members
      have the organisation's card charged per use for group places, where before the retainer covered them on its
      invoice -- a new kind of card charge for them. An organisation whose billing is suspended (overdue retainer
      invoice) is neither offered nor charged for group places.
    - A retainer member whose old config has group therapy on but **no cap** sees "Your organisation hasn't set how much
      it pays for a group place yet, so you pay for your place yourself." until the organisation sets one.
  - **Whom to tell** -- paid, running groups with a member on a retainer whose billing includes group therapy (their group
    places were covered automatically and now need the member to choose "Paid by", or to pay). It only finds **paid,
    running** groups. Run before deploying and send the list to those organisations' admins:

    ```sql
    SELECT g.id AS group_id, g.name, gu.user_id, om.organization_id
    FROM group_therapies g
    JOIN group_therapy_user gu ON gu.group_therapy_id = g.id AND gu.left_at IS NULL
    JOIN organization_members om ON om.user_id = gu.user_id AND om.status = 'ACTIVE'
    JOIN organization_member_billing_configs c ON c.organization_member_id = om.id
      AND c.mode = 'RETAINER'
      AND c.include_group_therapies = 1
      AND c.effective_from = (SELECT MAX(c2.effective_from) FROM organization_member_billing_configs c2
                              WHERE c2.organization_member_id = om.id AND c2.effective_from <= NOW())
    WHERE g.payment_type = 'PAID' AND g.status <> 'ENDED' AND g.deleted_at IS NULL
    ORDER BY g.id;
    ```
  - **Existing retainer invoice lines for group sessions -- run the report the same day as the deploy**, on each server,
    and keep the output: `php artisan organizations:report-group-overbilling | tee group-lines-$(date +%F).txt`. It lists
    every retainer line for a group session: SCRUM-596's reasons first, then `retainer_covers_no_groups` (a line that was
    right under the earlier rule). No real money had moved on any server when the rule changed (the product owner,
    2027-01-01), so:
    - **simulated lines** (Simulated = yes): `--fix` removes those on OPEN/FAILED invoices, so the organisations'
      invoices match the new rule;
    - **a real (not simulated) `retainer_covers_no_groups` line on an unsettled invoice**: `--fix` leaves it, listed as
      "real: ask the product owner", and the command **exits 1** while one is listed (as for any real unsettled line).
      A member was let into that session under the retainer (and it counts as paid for them -- the strict gate reads the
      line), so removing it leaves its counsellors unpaid: only with the product owner's yes, run
      `--fix --include-old-rule`;
      note that removing it **gates that held session again for the member** in a strictly gated group (it no longer
      counts as paid for them);
    - a SETTLED `retainer_covers_no_groups` line says "settled under the earlier rule -- nothing to do".
    Never from `deploy.sh` or the scheduler.
  - **"I'll pay for this therapy myself"**: migration `2027_01_10_000001` adds `therapies.organization_cover_declined_at`
    (nullable; nothing to backfill). Sessions that started before the choice stay the organisation's (billed when held,
    readable, never charged to the client); later ones are the client's. **Never `migrate:rollback` it** -- it erases
    every client's choice, and their organisation's retainer would cover (and be billed for) those therapies again from
    the next held session. Older code ignores the column.
  - **Locking:** every session status change now takes a one-to-one therapy's row lock before the session's
    (`SessionService::withSessionLock`), the order payments and price changes already use.
  - **`per_therapy_group_id`** on `organization_invoice_lines` (SCRUM-596) is left in place, inert: nothing writes it
    now; existing lines keep it.
  - **Rolling back** (code from before SCRUM-616): older code covers group places through a retainer again (for members
    whose retainer config has group therapy on and a cap), and ignores clients' opt-outs (the column stays): their
    organisation is billed again from the next held session. **A client who opted out of a therapy paid per therapy and
    then paid its whole price themselves would have their organisation billed too** -- refund the client, credit the
    organisation, or don't roll back. Find them first:

    ```sql
    SELECT id, addedby_id AS user_id, organization_cover_declined_at
    FROM therapies
    WHERE organization_cover_declined_at IS NOT NULL AND addedby_type = 'App\\Models\\User';
    ```
    (`therapies` has no `user_id` column: the client is `addedby_id`.) Lines removed by `--fix` stay removed.
- [ ] **Who paid is recorded separately (SCRUM-619 / SCRUM-593 M1):**
  - **Migration `2027_01_11_000001_add_payer_id_to_transactions_table`** adds `transactions.payer_id` (nullable, foreign
    key to `users`) and fills it with `user_id`. Adding the foreign key copies the `transactions` table
    (`ALGORITHM=COPY`, writes to it wait meanwhile): check its size first with `SELECT COUNT(*) FROM transactions;`
    and deploy at a quiet time if it is large. Safe to re-run.
  - **After deploying:** `SELECT COUNT(*) FROM transactions WHERE payer_id IS NULL;` must be `0`. If not (a row written
    by older code during the deploy), fill them: `UPDATE transactions SET payer_id = user_id WHERE payer_id IS NULL;`
  - **Before deploying (read-only report):** one-to-one therapies and sessions already paid twice. This change doesn't
    touch them; it only stops new ones. Handle any found by hand (refund one payment):

    ```sql
    SELECT t.for_type, t.for_id, t.user_id, COUNT(*) AS successes
    FROM transactions t
    WHERE t.status = 'SUCCESS'
      AND t.for_type IN ('App\\Models\\Therapy', 'App\\Models\\Session')
      AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.transaction_id = t.id AND r.status = 'SUCCESS')
    GROUP BY t.for_type, t.for_id, t.user_id
    HAVING COUNT(*) > 1;
    ```
    (Sessions of groups are included: they already had this rule since SCRUM-595, so they should return nothing.)
  - **Behaviour:**
    - A second successful payment for the same one-to-one therapy or session (the client's own, or their organisation's
      charge) is now recorded `ALREADY_PAID` and refunded automatically, as a group place already was (SCRUM-595).
    - Starting a checkout for a place while someone else's checkout for it is still open is refused with 409 "A payment
      for this is already in progress." (reachable once guardians can pay, SCRUM-593 M2).
    - With `PAYMENTS_SIMULATED` on, a real payment refunded this way waits like a `PRICE_CHANGED` one (see the
      SCRUM-612 entry above): its refund stays `PENDING` until the switch is off.
  - **Rolling back:** roll back the code only. **Never `migrate:rollback` this migration once SCRUM-593 M2 is live** --
    it erases who paid every payment (a guardian's payments would look like the ward's own). Older code ignores the
    column; rows it writes meanwhile have no payer, so after rolling forward again run
    `UPDATE transactions SET payer_id = user_id WHERE payer_id IS NULL;`. The column stays nullable for this reason.
  - **Guardians paying (SCRUM-620 to SCRUM-622, SCRUM-593 M2-M4):** no migration of their own; they write
    `payer_id` different from `user_id` (a guardian paying for their ward). Post-deploy check as above (no NULL
    `payer_id`). Rolling back is code only. Rolling the code back to before SCRUM-619 would treat a guardian's payment
    as the ward's own (the ward could ask for its refund, and the guardian would lose their receipt), so roll back no
    further than SCRUM-619 once any row has `payer_id <> user_id`:
    `SELECT COUNT(*) FROM transactions WHERE payer_id <> user_id;`.
- [ ] **Simulated payments are off (SCRUM-561, TT-7.12):**
  - **`PAYMENTS_SIMULATED` is unset or `false` on the live site.** It is the "payments off" switch for a testing server:
    paid features become free, and every money record made while it is on is marked simulated and never sent to
    Paystack. Default `false`.
  - **Don't turn it on anywhere -- the testing server included -- until SCRUM-561's M2-M6 are merged.** Until a money
    flow is converted, the switch makes it fail closed: checkout, card registration, retainer settlement, payouts and
    refunds all refuse with "Payments are switched off on this server for testing" (and payout jobs retry and fail).
  - It is only allowed when `APP_ENV` is exactly `local`, `testing` or `staging` **and** neither Paystack key is live
    (`PAYSTACK_SECRET_KEY` not `sk_live_...`, `PAYSTACK_PUBLIC_KEY` not `pk_live_...`). Anywhere else -- `production`,
    `prod`, a typo -- **the app refuses to boot** with it on (`PAYMENTS_SIMULATED is on, but ...`). Every artisan
    command and every request fails, so what that does depends on when it is set:
    - **On a deploy (EC2, `scripts/deploy.sh`)**: the first artisan call fails -- `artisan down` (around line 65), before
      the code changes, so the site stays up on the old code and the deploy job fails. (The script runs
      `config:clear`, not `config:cache`, later on.) `composer install` fails too: its `package:discover` boots the app.
    - **Edited into `.env` on a running server (code already live, config not cached)**: an **immediate full outage** --
      every web request and every scheduler run fails at once, and the queue workers and Reverb fail the moment they
      restart and can't start again.
    - **Production image (`docker/prod`)**: every container caches its config from its own env at start
      (`artisan optimize` in `docker/prod/run`), so a container with the switch on outside the allow-list doesn't start.
  - **Recovery:** set `PAYMENTS_SIMULATED=false` (or, on a testing server, fix `APP_ENV` or the keys), then:
    - production image: just restart/recreate the containers with the fixed env -- each rebuilds its config cache;
    - EC2/host installs **only if the config was cached by hand** (`php artisan config:cache`): delete
      `bootstrap/cache/config.php` first -- `php artisan config:clear` boots the app too, so it fails the same way.
      Without a cached config, fixing `.env` is enough.
  - **After changing `PAYMENTS_SIMULATED` on purpose (testing server):** `php artisan config:cache` if the config is
    cached; `php artisan queue:restart`; and recreate the queue and Reverb containers (`docker compose up -d
    --force-recreate queue reverb`, or the image's worker/scheduler/reverb roles), so every long-running process reads
    the new value. A record's simulated flag is fixed when it is made, so flip it in a quiet window.
  - Three migrations, all online-safe on MySQL 8 and safe to re-run after a partial failure (each step is skipped when
    already done): `2027_01_01_000006` adds an `is_simulated` boolean (default `false`, an INSTANT add, no index) to
    `transactions`, `counsellor_earnings`, `organization_earnings`, `counsellor_payouts`, `organization_payouts`,
    `organization_invoices`, `refunds`, `counsellor_payout_accounts`, `organization_payout_accounts` and
    `organization_payment_instruments`; `2027_01_01_000007` adds a nullable `payments_simulated_at` to `therapies` and
    `group_therapies`; `2027_01_01_000008` adds `is_simulated` to `organization_invoices`' unique key (organisation,
    currency, period) -- the new unique index is built, then the old one dropped. With the switch off nothing writes
    either column, so every existing row stays real and nothing behaves differently.
  - Rolling back is code-only; the columns can stay. Rolling back `000008` fails if a period has both a real and a
    simulated invoice (only possible on a server that had the switch on) -- delete the simulated ones first.
  - A real payout queued while the switch is on is held, not sent (SCRUM-565): its job fails before it marks anything
    as sent, so the payout stays PENDING and a failed-job alert fires. After turning the switch off, run
    `php artisan queue:retry all` (or re-dispatch the payout if failed jobs were pruned) and it is sent normally.
  - SCRUM-566 adds `2027_01_02_300001`: an `opened_while_simulated` boolean on `organization_invoices` (default `false`,
    an INSTANT add, safe to re-run, reversible -- `down()` drops it). It marks a billing period that opened while the
    switch was on, so the rest of that period stays free after the switch goes off.
  - **Moving a server from simulated to real billing (turning the switch off for good).** Real cards can only be
    registered once the switch is off, and the retainer settlement sweep (`settle-due-organization-invoices`, daily at
    03:00 in `APP_TIMEZONE`, UTC by default) then charges every due real invoice. An organisation still holding only a
    simulated card fails that charge and **has its billing suspended**, and only an admin can lift a suspension. So:
    1. **Before switching off, list who is at risk.** Organisations with a due real invoice and only a simulated card
       (these fail at the first real sweep), and organisations whose current period already has a real invoice (it
       comes due at the end of the period):
       ```sql
       -- Due now: fails and suspends at the first real sweep unless a real card is registered first.
       SELECT i.organization_id, i.id AS invoice_id, i.period_start, i.period_end
       FROM organization_invoices i
       JOIN organization_payment_instruments p ON p.organization_id = i.organization_id AND p.is_simulated = 1
       WHERE i.is_simulated = 0 AND i.status = 'OPEN' AND i.period_end < CURDATE();

       -- Current period billed for real: needs a real card before the period ends.
       SELECT i.organization_id, i.id AS invoice_id, i.period_end,
              COALESCE(p.is_simulated, 1) AS no_real_card
       FROM organization_invoices i
       LEFT JOIN organization_payment_instruments p ON p.organization_id = i.organization_id
       WHERE i.is_simulated = 0 AND i.status = 'OPEN' AND i.period_end >= CURDATE();

       -- Every organisation whose card on file is simulated (pay-per-use is refused until it is replaced).
       SELECT organization_id FROM organization_payment_instruments WHERE is_simulated = 1;
       ```
    2. **Turn the switch off right after a 03:00 run**, so there is close to a day before the next one. Follow
       "After changing `PAYMENTS_SIMULATED` on purpose" above: `php artisan config:cache` if the config is cached,
       `php artisan queue:restart`, and recreate the queue and Reverb containers. The scheduler runs in the queue
       container and reads the switch (`SimulatedPayments::isOn()`), so a process still on the old value keeps
       treating payments as simulated.
    3. **Tell each at-risk organisation's admins** (from step 1) to register a real card on their payment method
       page before the next 03:00 run, and give them that deadline.
    4. **After the first real sweep,** open the admin billing page (`/administrator/organization-billing`) and lift by
       hand any suspension the cutover caused, once that organisation has a real card and its invoice is paid
       (retry the failed invoice there first).
    5. **Reconcile dropped credits.** A real card replaced by a simulated one lost its pending verification credit
       (logged as "A real organization payment instrument was replaced with a simulated one -- its pending credit was
       not carried over"). Search the logs for that line and credit each organisation by hand.
    - Real retainer invoices that came due while the switch was on were left open on purpose (never charged through
      the simulated client). The first sweep after the switch goes off charges them, or fails and suspends the
      organisation if it still has only a simulated card.
  - **Organisation revenue share on a testing server (SCRUM-567).** Not on the February 2027 first-access test server:
    organisations are off there (SCRUM-600), and the revenue share is a sub-flag of them. On a testing server that
    offers organisations, testers trying organisation revenue, payout accounts and payouts while payments are simulated
    need `ORGANIZATIONS_ENABLED=true` and `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true` as well as
    `PAYMENTS_SIMULATED=true`. With it off, the
    organisation revenue page, payout account and payout routes are a 404 and the dashboard has no Payouts section,
    simulated or not. This is the testing server only: the production rule above (it stays `false` in production
    until SCRUM-553 and the rest of its list are done) is unchanged. After setting it, follow "After changing
    `PAYMENTS_SIMULATED` on purpose" above (`config:cache` if cached, `queue:restart`, recreate queue and Reverb).
    - While the switch is on, an organisation's payout account is taken with no Paystack call and saved as simulated
      (SCRUM-565). It still goes through the platform administrators' review, but is usable as soon as it is
      approved. Withdraw runs a simulated payout of the simulated balance only, which ends "Simulated: not sent". A
      failed simulated payout is told to the organisation (labelled) and never emailed to the administrators.
    - **When the switch goes off,** an organisation whose payout account is simulated can't be paid (the dashboard
      says so, and Withdraw is off) until an owner adds the payout account again with real details. That account
      then goes back through review and the full wait after approval. Simulated revenue stays on the revenue page in
      its own "Simulated revenue" section ("Never paid out"). No payout ever claims it, and no money is owed.
      Organisations on a simulated payout account:
      `SELECT organization_id FROM organization_payout_accounts WHERE is_simulated = 1;`
  - **Refunds of real payments wait while the switch is on (SCRUM-568).** A client can still ask for a refund of a
    real payment (one made before the switch went on), but an administrator's approval is refused ("Payments are
    simulated on this server, so a real payment can't be refunded here yet") and the request stays pending. After the
    switch goes off, open `/administrator/refund-requests` and approve the ones still waiting. A refund of a simulated
    payment always runs through the simulated client, switch on or off, and never reaches Paystack.
  - **Where administrators see simulated records (SCRUM-569).** Every admin finance figure and list is real records
    only; simulated ones are in a separate, labelled "Simulated" section, shown only while the switch is on or once a
    simulated record exists (a production server never shows it):
    - `/administrator` (overview): the Platform money table is real; a "Simulated, <period>" table follows it, with
      the same rows plus the commission given up.
    - `/administrator/payouts`: the Counsellor payouts and Organisation payouts tabs are real; the **Simulated** tab
      lists simulated counsellor payouts, organisations with a simulated balance and simulated organisation payouts.
      **Pay out is offered only on the list the switch pays**: while the switch is on, a real balance reads "Paid out
      once payments are real again" and Pay out is on the Simulated tab; once it is off, a simulated balance reads
      "Never paid out". (The counsellor "Trigger a payout" card already shows the balance it would pay, labelled.)
    - `/administrator/refund-requests`: refunds of simulated payments (requests waiting and failed refunds) are in
      their own section below the real lists. A failed simulated refund needs no follow-up.
    - `/administrator/organization-billing`: the billing-problem list (and the overview's to-do count) counts failed
      **real** invoices only; simulated retainer invoices are listed below, every status, with Retry for a failed one.
  - **Migration `2027_01_03_000001` (SCRUM-569)** adds a single-column index on `is_simulated` to `transactions`,
    `organization_earnings`, `counsellor_payouts`, `organization_payouts`, `organization_invoices` and `refunds`.
    `ADD INDEX` is MySQL 8's default in-place change with no table lock (writes go on), but it reads each table once
    -- on a large `transactions` table run it in a quiet window.
    - **Before running,** check for long-running transactions (`SHOW PROCESSLIST;` or
      `SELECT * FROM information_schema.innodb_trx;`): the index needs a brief metadata lock, which waits behind them
      (and makes queries queue behind it). If the migration sits waiting on a metadata lock, cancel it and retry once
      they finish -- it is safe to re-run (each table is skipped when already done).
    - **After deploying,** check it is there:
      `SHOW INDEX FROM transactions WHERE Key_name = 'transactions_is_simulated_index';` (one row).
    - **Rollback:** a code-only rollback does **not** need the index dropped (older code ignores it). To drop it, use
      `php artisan migrate:rollback --path=database/migrations/2027_01_03_000001_add_is_simulated_indexes_to_money_tables.php`
      (not `--step=1`, if a later migration ran in the same release); it drops only these indexes.
  - **Payout requests now carry `simulated`** (the counsellor's Withdraw, the organisation owner's Withdraw, and the
    admin's on-behalf triggers for both): a request without it is refused (422), and one whose page showed the other kind of balance is refused
    (409, "Reload the page"). Deploy the frontend with the backend. A page opened before the deploy and not reloaded
    sends no `simulated`: the server refuses it (422) and the page shows "Something changed since this page was opened.
    Please reload the page and try again." -- nothing is paid out until they reload.
  - **Emails about simulated records** carry one label: the subject starts `[Simulated] ` and the first line says no
    real money moved. A mail filter on that prefix catches all of them.
  - **The paid-therapies audit** (`php artisan payments:audit-paid-therapies`) lists therapies started while payments
    were simulated under their own "Simulated" heading and never counts them in its exit code.
  - **Paystack webhooks never change a simulated record** -- a transaction (payment, organisation charge, invoice
    settlement, card registration), a counsellor or organisation payout, or a refund. Such an event is ignored and
    logged as "A Paystack webhook named a simulated ... -- ignored." with the record's id. Seeing one on a live site
    means a forged or misdirected event: check the webhook source.
  - **The testing server for the first-access test (SCRUM-570).** What testers see and how to try each flow:
    `documentation/features/scrum-561-payments-off-switch.md`, part (a).
    - **No demo seeding on the testing server (the user, 2026-12-30).** Don't run any seeder there, and never set
      `ALLOW_DEMO_SEED`. The demo accounts have the published password `password`. The only account made there is a
      platform super administrator, created by `php artisan talktherapy:bootstrap` (see "Setting up a new server"
      below -- the same steps as production, two-factor sign-in for administrators included). Testers sign up for their own accounts. The administrator verifies them,
      and will create and verify users, counsellors and guardianships from the admin area once SCRUM-573 is done.
    - **Env:** `APP_ENV=staging` (the only allowed value besides `local` and `testing`; never `production`),
      `APP_DEBUG=false`, `PAYMENTS_SIMULATED=true`, Paystack **test** keys or none, and `ORGANIZATIONS_ENABLED` unset
      or `false` (organisations are off for this test, SCRUM-600; so no `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED`). The amber "Testing: payments are off." bar on every page confirms the switch is on.
    - **Real email and a running worker.** Testers need the real `[Simulated]` emails (payouts, refunds, payout
      account review). Set real `MAIL_*` delivery, not a catcher, and run the **worker** role (and exactly one
      **scheduler**). Simulated payouts, refunds and invoice settlements finish on the worker, not in the request.
    - **After changing the switch** on the production image (`docker/prod`): recreating the containers is enough.
      Every long-running role runs `artisan optimize` on start, so it caches the new value. On a host install, follow
      "After changing `PAYMENTS_SIMULATED` on purpose" above.
    - **Rollback:** turn the switch off (`PAYMENTS_SIMULATED=false`, then recreate the containers). Simulated rows
      stay as they are: labelled, kept out of every real total, never paid out, and never sent to Paystack. Real
      payments resume at once. See "Moving a server from simulated to real billing" above for the organisations'
      cards and invoices.
- [ ] **Admin "Create user", account invites and the account-setup log (SCRUM-574, SCRUM-573 M1):** two migrations,
  one optional env var, a queued email and two daily scheduled clean-ups.
  - [ ] **MySQL triggers.** `admin_account_setup_events` is append-only, enforced by database triggers (as
    `admin_content_accesses`). With binary logging on, MySQL needs `log_bin_trust_function_creators=1` before migrate
    (a provider setting on managed MySQL, `my.cnf` on our own box). If migrate fails with error **1419**, set the flag
    and run `php artisan migrate` again: the table is created only once, and the triggers are added on the re-run.
  - [ ] **`INVITE_EXPIRE_MINUTES`** (optional): how long an invite link works. Default 10080 (7 days); under 60, or
    not a number, falls back to 10080. After changing it: `php artisan config:clear` (or `optimize`) and
    `php artisan queue:restart`.
  - [ ] **Invites are emailed from the queue**: a running **worker**, real `MAIL_*` delivery (not a catcher), and the
    right `APP_URL` (the link is built from it). Without a worker no invite goes out. An administrator can send one
    again from the account's row ("Resend invite").
  - [ ] **The scheduler** removes expired tokens daily (`auth:clear-resets` and `auth:clear-resets invites`); exactly
    one scheduler must run.
  - **Access logs:** the invite token is in the link's URL (`/invite/{token}?email=...`), so it appears in web-server
    and proxy access logs while it is valid (up to 7 days). The page sends `Referrer-Policy: no-referrer`. Keep access
    logs restricted, as for password-reset links.
  - **Rollback:** a code-only rollback needs no database change (older code ignores both tables). The audit table's
    `down()` refuses in production -- once the tools have been used there, never roll back past
    `2026_12_30_100000_create_admin_account_setup_events_table.php`. `account_invite_tokens` can be rolled back on its
    own (`migrate:rollback --path=database/migrations/2026_12_30_100001_create_account_invite_tokens_table.php`); any
    pending invites then stop working and must be sent again.
- [ ] **Guardianships list and admin "Link guardian" (SCRUM-577, SCRUM-573 M4):** one migration,
  `2026_12_30_200000_add_guardianship_id_index_to_admin_account_setup_events_table.php`, adds an index on
  `admin_account_setup_events.guardianship_id`. It is an online index build with no trigger or binlog requirement, and
  it can be rolled back on its own (`migrate:rollback --path=...200000...`); that drops only the index. The audit
  table's never-roll-back rule above still applies to `2026_12_30_100000`. No new env vars.
- [ ] **Support inbox (SCRUM-580, SCRUM-560 M2):** one migration, `2027_01_04_000001_add_support_inbox_to_contacts_table.php`
  (new `contacts` columns and indexes, the `handled_by` foreign key -- a brief table copy on a small table -- and the
  `contact_events` table). No new env vars. "Contact us" now posts to `/support/messages` (a web route).
  - **Rollback:** roll back the code, not the migration. Old code ignores the new contacts columns and contact_events.
    Rolling back 2027_01_04_000001 drops every message's handled state and its history (and from SCRUM-582 the
    replies); dump them first (`mysqldump <db> contact_events contacts`). Old pages post to `/api/contacts`, which this
    release removed, so roll back code and assets together.

- [ ] **Price lock and price history (SCRUM-592):** one migration, `2027_01_05_000001_create_therapy_price_changes_table.php`
  (a new table; plain `php artisan migrate`, no trigger or binlog requirement). No new env vars.
  - **What changes.** A therapy's or group's price (payment type, amount, currency, in-person amount, per therapy/per
    session) can no longer be changed once anyone has paid (or a payment started within the last hour is pending) or a
    session has been held; a session's paid/free switch locks once that session has a payment. Each price change
    before that is recorded in `therapy_price_changes`.
  - **Rollback:** roll back the code, not the migration -- old code ignores the table. Rolling back the migration
    deletes the price history; dump it first (`mysqldump <db> therapy_price_changes`).
- [ ] **Message topics belong to their therapy (SCRUM-603):** no migration. Once per server, after the deploy:
  1. Report: `php artisan messages:clear-mismatched-topics`. It changes nothing and prints the count and
     `message id:topic id` pairs (never content). **Keep that output** (it is how to undo step 2:
     `UPDATE messages SET therapy_topic_id = <topic id> WHERE id = <message id>`).
  2. Off-peak, if it found any: `php artisan messages:clear-mismatched-topics --clear`. It removes only the topic from
     those messages (no content, `updated_at` unchanged).
  3. Run the report again: it must say "No message has a topic of another therapy."
  4. Record the date, who ran it and the count in the release notes.
- [ ] **Administrators without a date of birth (SCRUM-589):** no migration. On a server set up before this release
  (the bootstrap didn't ask for one then), find administrators with no date of birth:
  `SELECT u.id, u.username FROM users u JOIN administrators a ON a.user_id = u.id WHERE u.dob IS NULL;`
  Set an adult date of birth for each (their profile, or the admin area) before they take part in a therapy as a
  client or member: administrators now follow the guardian rules there, and no date of birth counts as a minor (paused
  until a guardian is added). Overseeing as an administrator is unaffected.
- [ ] **Paid sessions of public therapies (SCRUM-601):** no migration, no env vars. Behaviour change to tell support
  about: an unpaid client or member of a **public** therapy or group with the strict payment gate on now gets the
  payment prompt when opening its page (redirected home with "Pay to continue"), as in a private one. Outsiders still
  see the public page, but a paid session they can't read is listed as "Session (payment needed to see the details)",
  with no name, topics or cases. `GET /api/therapies/{id}/sessions` and `/topics` are now throttled (120 a minute).

- [ ] **Compensation amounts in minor units, money input ceilings, guardian access (SCRUM-607/608/609):** one data
  migration, `2027_01_06_000001_convert_compensation_amounts_to_minor_units.php`, and one optional env var.
  - **What the migration does.** An organisation's fixed compensation amount and a negotiated rate were saved in whole
    units (500 = GHS 500) but used as pesewas/cents, so a counsellor was billed and paid a hundredth of the agreed
    amount. The migration multiplies `organization_counsellor_compensations.amount` (FIXED rows) and
    `negotiated_rate_amount` (PERCENTAGE rows of a NEGOTIATED_RATE basis) by 100, and the same two values in the terms
    of every compensation negotiation (`requests.data`). It refuses before changing anything, naming the row ids, if a
    value is too large to multiply. Charges and earnings made before it are not recalculated (payments are simulated on
    every server today, and no server has compensation rows yet).
  - **It must run with the site in maintenance mode, before the new code takes traffic:** new code reading old (whole
    unit) values, or old code reading converted ones, gets every amount wrong by a factor of 100. `scripts/deploy.sh` already
    runs `artisan down` before `artisan migrate --force`, so a normal deploy does this. With the production image, run
    the `migrate` role while the web and worker roles are stopped or still in maintenance mode.
  - **Env var (optional):** `MONEY_MAX_PRICE_MAJOR` (default `1000000`, `config/limits.php`) -- the largest amount anyone
    may type into an amount field (a therapy's or group's price, a counsellor's rate, compensation terms, a minimum
    payout), in whole units whatever the currency. After changing it: `php artisan config:clear` (or `config:cache`).
  - **Behaviour to tell support about:** a guardian sees (and is told about) a ward's private therapies, groups and
    video consent only while the guardianship counts and the ward is under 18 -- a former guardian of a ward who turned
    18 loses them. Amount fields now refuse 0 or less on a paid price, more than two decimals, and the ceiling.
  - **Rollback -- in this order, or every compensation amount is read 100 times too large and charged as such:**
    1. With the **new code still checked out**, put the site in maintenance mode and run
       `php artisan migrate:rollback --path=database/migrations/2027_01_06_000001_convert_compensation_amounts_to_minor_units.php --force`.
    2. Only then deploy the previous SHA.
    `down()` divides by 100 and rounds: an amount entered with pesewas/cents after this release loses them.

- [ ] **Guardian leftovers, paid session status, retainer group billing, late abandons (SCRUM-610/605/596/559):** one
  schema migration, `2027_01_07_000001_add_per_therapy_group_id_to_organization_invoice_lines_table.php` (a nullable
  `organization_invoice_lines.per_therapy_group_id`, a foreign key to `group_therapies`, and a unique key on it with
  `user_id` and `counsellor_id`; existing rows stay null, so it adds cleanly). No env vars.
  - **Rollback, in this order:** 1. deploy the previous SHA; 2. only then run
    `php artisan migrate:rollback --path=database/migrations/2027_01_07_000001_add_per_therapy_group_id_to_organization_invoice_lines_table.php --force`
    (it drops the foreign key, the unique key and the column). The old code never reads the column, so it runs fine
    while the column is still there; the new code needs it.
  - **After deploying, run the over-billing report by hand -- first WITHOUT `--fix`, and save its output** (for example
    `php artisan organizations:report-group-overbilling | tee overbilling-$(date +%F).txt`). It lists retainer invoice
    lines that over-billed group therapy before the fix: a group paid for once per therapy billed again for later
    sessions, a FREE session of a paid group, or a member whose billing config left group therapy out. It changes nothing
    without `--fix`.
  - **`--fix` hard-deletes** the listed lines on OPEN or FAILED invoices (each re-checked under its invoice's lock), and an
    OPEN/FAILED invoice left with no lines -- unless a settlement payment was recorded against it, which it keeps and
    names. There is no undo except the saved output. Lines on SETTLED invoices are only listed -- credit those
    organisations by hand. A PENDING invoice is being settled: run it again once that resolves.
  - Exit code: 1 while a real (not simulated) line is left that the command can act on (on an OPEN, FAILED or PENDING
    invoice); lines only needing a manual credit don't count. **Never put it in `scripts/deploy.sh` or the scheduler** --
    it is a one-off for a person to run and read.
  - **Behaviour to tell support about:** a member who hasn't paid for a paid session (and isn't covered) can no longer
    start, end, confirm, abandon or fail it, and isn't offered those buttons. A running session can't be abandoned once
    half its booked time has passed (only ended). A payment started while its price, payment type, per or (for a session)
    online/in-person type is being changed is refused with "The price changed while your payment was starting". An
    organisation's retainer no longer covers or bills group therapy when the member's billing config leaves it out. A
    date-of-birth change waits on an administrator whenever the ward has no guardian who counts, and a guardian who no
    longer counts is no longer shown on it. A guardian's list of their ward's groups shows a group the ward only joined
    by its name, without a link.
  - An administrator closing someone else's session now shows in the admin content accesses list as "closed a session
    (abandoned)", and on Your data for everyone who took part in that session.
- [ ] **Session-live announcements without Alerts (bugfix/session-join-fixes):**
  - **Migrations:** `2027_01_12_100000_drop_alerts_table` drops the `alerts` table (its rows only ever lived a minute;
    nothing is lost) and `2027_01_12_100001_add_end_time_index_to_discussions_table` adds an index on
    `discussions.end_time`. Both are online-safe (a drop, and a secondary index MySQL 8 builds in place without blocking writes) and safe to
    re-run (`dropIfExists`; the index is guarded with `Schema::hasIndex` both ways).
  - **After deploying:** `php artisan schedule:list | grep broadcast-started` shows the every-minute
    `broadcast-started-sessions-and-discussions` task.
  - **What changes:** every session and discussion is announced once when it becomes active (from five minutes before
    its start), whether or not anyone had its page open -- the therapy page and the chat page both switch to it without a
    reload. A session's pop-ups and emails (due, started, waiting for its start or end to be confirmed) open its **chat
    page** when it is online; in-person sessions, and a member who hasn't paid for a payment-gated session, get the
    therapy page. A browser tab still running the old code POSTs `/api/alerts` once and gets a 404 (only logged to its
    console).
  - **Rollback:** with the new code still checked out, run
    `php artisan migrate:rollback --path=database/migrations/2027_01_12_100000_drop_alerts_table.php --force` (and the
    same for `..._100001_add_end_time_index_to_discussions_table.php` if wanted) **before** checking out the older code,
    which needs the `alerts` table back. Never a plain `migrate:rollback`: the same batch may contain SCRUM-619's
    `payer_id` migration.
- [ ] **A minor asks a guardian to pay (SCRUM-624, SCRUM-593 M6):**
  - **Migration first:** `2027_01_13_000001_create_guardian_payment_asks_table` creates `guardian_payment_asks` (a new,
    empty table; online-safe; guarded with `Schema::hasTable`). Run it **before** the new code serves traffic: the home,
    therapy and group pages query it for every signed-in minor with a guardian (`GetGuardianPaymentAskStateAction`), so
    new code on an unmigrated database fails those pages for minors.
  - **After deploying:** `php artisan schedule:list | grep prune-guardian-payment-asks` shows the daily (03:40) prune of
    asks older than 7 days.
  - **What changes:** a minor with a guardian that counts sees "Ask a guardian to pay" next to their own pay button (not
    on a place whose payments are simulated). Their guardians who could pay for it get an in-app notice and an email
    (always sent, whatever their notification choices) linking to the ward's "Pay for" section of the Guardian Hub. Once
    per place a day, and at most 5 places a day per ward.
  - **Rollback:** drain the queue first (`php artisan queue:work --stop-when-empty`, or wait until the `jobs` table has no
    `WardAskedGuardianToPayNotification` job) -- older code can't unserialize a queued one, and it would land in the
    failed jobs. Then deploy the previous code, and only then run
    `php artisan migrate:rollback --path=database/migrations/2027_01_13_000001_create_guardian_payment_asks_table.php --force`
    (never a plain `migrate:rollback`: the same batch may hold other migrations). Notices already stored stay in
    `notifications`; older code doesn't know their class, so the notification centre lists each as "You have an update"
    with no link (`NotificationCenter::present`, which logs one warning per unknown type per process) -- nothing breaks.
    To remove them instead:
    `DELETE FROM notifications WHERE type = 'App\\Notifications\\WardAskedGuardianToPayNotification';`

## Setting up a new server (SCRUM-572)

The only setup a new server gets -- the first-access test server and production alike. **No seeder runs on a server,
ever** (the user, 2026-12-30): `DatabaseSeeder` and every demo seeder refuse outside local and testing, `ALLOW_DEMO_SEED`
is never set there, and the production image can't run them anyway (no Faker). Testers and real people sign up for
their own accounts.

In order:

- [ ] **The database allows the migrations' triggers.** Several migrations create append-only triggers, and MySQL with
  binary logging refuses them (error 1419) unless `log_bin_trust_function_creators=1` is set, or the migrating user has
  enough privilege (`SUPER`/`SET_USER_ID`). On a managed MySQL it is a provider setting: on DigitalOcean, check it can be
  set before choosing it (not yet verified, see `deployment-options.md`). On a self-hosted box (e.g. Hetzner), put it in
  `my.cnf` under `[mysqld]` (or `SET PERSIST log_bin_trust_function_creators=1;` as root). See the 1419 notes under
  the individual migrations above.
- [ ] **Mail works** (real `MAIL_*`, see Settings). The command never changes an existing administrator, so once one
  exists, "Forgot password" is the only way back into it if its password is lost.
- [ ] **Two-factor sign-in is required for administrators** before the first sign-in: `TWO_FACTOR_ENABLED=true` and
  `TWO_FACTOR_ADMINS_REQUIRED_FROM` set to a past date (`YYYY-MM-DD`), on the test server and production. Then the first
  sign-in leads straight to setting it up. If it isn't, the command warns -- sign in at once and set it up anyway.
- [ ] **Migrate** with the `migrate` role, as on every deploy: `docker run --rm $ENV talktherapy:<sha> migrate`.
- [ ] **Bootstrap** the first platform super administrator and the reference data (languages, religions, therapy
  cases, professions, licensing authorities). Use the same env file as `migrate` (the app's own database user is
  enough) and, when the database is a container, the same `--network`. `docker/prod/run` runs anything that isn't a
  role name as given, so `php artisan ...` works on the image as is.

  Preferred, at a terminal on the server -- asks for the password twice without showing it:

  ```bash
  docker run --rm -it $ENV talktherapy:<sha> php artisan talktherapy:bootstrap \
    --username=<username> --email=<email> --first-name=<first name> --last-name=<last name> --dob=<YYYY-MM-DD>
  ```

  Scripted, with the password piped in and never written to disk:

  ```bash
  read -rs PW
  printf '%s\n' "$PW" | docker run --rm -i $ENV talktherapy:<sha> php artisan talktherapy:bootstrap \
    --username=<username> --email=<email> --first-name=<first name> --last-name=<last name> --dob=<YYYY-MM-DD> \
    --password-stdin
  unset PW
  ```

  If a file really must be used, keep it in memory and private: `install -m 600 /dev/null /dev/shm/admin-pw`, write the
  password into it, pipe it in (`... --password-stdin < /dev/shm/admin-pw`), then `rm` it. `shred` protects nothing on
  journaling filesystems or SSDs, so don't rely on it on disk. Never put the password in an option or an env file.
  - **The password:** at least 12 characters (or `PASSWORD_MIN_LENGTH`, if higher) and at most 72 bytes (what a
    password hash reads), with upper and lower case, a number and a symbol, not containing the username or email. With
    `PASSWORD_CHECK_BREACHES` on (the default) it is also checked against Have I Been Pwned (only the first 5
    characters of its SHA-1 hash are sent); if the service doesn't answer within `PASSWORD_BREACH_CHECK_TIMEOUT`
    seconds, the password is allowed, as on sign-up. It is never printed or logged.
  - **The username** follows the sign-up rule (ASCII letters, numbers, `-` and `_`); the username and email must not
    belong to any account yet. It never promotes an existing account. The success line repeats the email: check it
    for a typo before going on.
  - **The account** has its email marked verified and a verified super administrator record, like the local seed's.
    **It needs a date of birth** (`--dob=YYYY-MM-DD`, 18 or over; asked at a terminal when left out, refused without
    it when scripted): since SCRUM-589 administrators follow the guardian rules like anyone when they take part in a
    therapy as a client or member, and an account without a date of birth counts as a minor there.
  - **Safe to run again:** once an active super administrator exists (an account that isn't closed or suspended), it
    creates no account, changes none (their password above all), asks for no password and ignores the options -- it
    only adds reference data that's missing, matched by name, never changing or deleting a row an admin edited. It
    exits 0 when everything is in place, and 1 (creating nothing) on a refused password or identity.
  - **One run at a time:** it holds a database lock (`GET_LOCK('talktherapy:bootstrap')`) for the whole run. A second
    run waits up to 10 seconds, then refuses (exit 1) without doing anything.
  - **`--recover`:** when no active super administrator is left but closed or suspended ones exist, it refuses and
    names them (id, username, closed or suspended). Restore one of them if you can. If a new one is really needed, run
    again with `--recover`; it is logged as a warning with the inactive ids. A fresh, empty platform needs no flag.
  - Everything it creates is in one database transaction: a failure leaves nothing behind.
- [ ] **Record** the date, who ran it, and the administrator's id from the output. Its log line goes to the stderr of a
  `--rm` container and is gone afterwards.
- [ ] **Sign in** as that administrator at `APP_URL/login`, set up two-factor sign-in, and open `/administrator`.
- **A mistaken bootstrap on a fresh server** (wrong email or username, a typo): nothing else is in the database yet,
  so drop and recreate the database, then migrate and bootstrap again. Not on a server people already use: there, an
  administrator corrects the account from the admin area.

## Existing uploads (SCRUM-506)

- [ ] **Treat it as a possible compromise, not a clean-up.** Until SCRUM-506, post, how-to step, report evidence
  and chat uploads weren't validated, and the stored extension came from the file's detected type. So a PHP file
  was stored as `<hash>.php` under `storage/app/public/others/`. Any nginx that sends every `.php` URL to php-fpm
  (as the dev config did) would then **run it** when someone requested `/storage/others/<hash>.php`. That makes any
  `.php`, `.phtml` or `.phar` file under `storage/app/public` a possible **webshell**, and any `.html`, `.htm`,
  `.svg`, `.xml` or `.js` file a possible **stored XSS** on the app's own origin. In every real environment that
  already has uploads, before launch:
  1. Find them:
     `find storage/app -type f \( -iname '*.php' -o -iname '*.phtml' -o -iname '*.phar' -o -iname '*.html' -o -iname '*.htm' -o -iname '*.svg' -o -iname '*.xml' -o -iname '*.js' \) -ls`
     (all of `storage/app`, the private disks included). Also check the `files` table for rows whose `name` ends in
     one of those extensions.
  2. **Before deleting anything**, search the nginx and proxy/load-balancer access logs (as far back as they go)
     for requests to those files, for example `grep -E 'GET /storage/[^ ]*\.(php|phtml|phar)' access.log*`, plus
     the `.html`/`.svg` names you found. **If any `.php`/`.phtml`/`.phar` request returned anything but 404, stop
     and escalate it as a security incident.** Keep the files, the logs and the uploader's account for
     investigation: code may have run as the PHP user, with the app's `.env` secrets.
  3. If there were no such requests, keep a copy of each file and note who uploaded it (`files.addedby_*`). Then
     delete the blob, its `files` row and the `fileables` rows that point at it.
- [ ] The production nginx has the two SCRUM-506 rules from `docker/nginx/default.conf`: only `/index.php` goes to
  php-fpm, and `location ^~ /storage/` serves uploads as static files only. Check it: request
  `/storage/anything.php` and confirm a 404 from nginx, and `/storage/<an image>` and confirm the response has
  `X-Content-Type-Options: nosniff`.
- [ ] Upload limits: PHP `upload_max_filesize=12M` and `post_max_size=64M`, nginx `client_max_body_size 64m` (10 MB
  a file, up to 10 files a request).

## The proxy

- [ ] It sets `X-Forwarded-Proto` (https), `X-Forwarded-For`, and `Host` / `X-Forwarded-Host` equal to
  `APP_URL`'s host.
- [ ] It **strips any `X-Forwarded-*` headers a client sent**.
- [ ] Without the forwarded scheme and host, signed links (email verification for users and counsellors, confirming a new account email -- SCRUM-427, the
  two-factor reset cancel link -- SCRUM-424)
  fail their signature check with a 403. The link is signed as `https://APP_URL/...`, but the request
  would look like `http://...`.

## Route caching (optional, SCRUM-426)

- [ ] Route names are unique since SCRUM-426 (CI checks it), so `php artisan route:cache` works. `scripts/deploy.sh`
  doesn't run it. If routes are cached, re-run `route:cache` after every deploy that touches `routes/` (a stale cache
  serves the old routes), and run `route:clear` before rolling back to a commit older than SCRUM-426 (those can't be
  cached). If it's added to `deploy.sh`, make it best-effort: a failed cache must not leave the site in maintenance
  mode -- `artisan route:cache || { artisan route:clear || true; }`. Ziggy (`@routes`) reads the routes on each
  request, so the frontend build needs nothing.

## Health checks and monitors

- [ ] A load-balancer or uptime probe calling `/up` or `/api/health/scheduler` sends the **public Host
  header**. A probe calling the app by IP address or an internal name gets a 400 (SCRUM-397). The
  alternative is to answer the probe at nginx or the load balancer. The Docker Compose healthcheck is
  file-based and unaffected.
- [ ] **Production image (SCRUM-505):** `/up` is exempt from that inside the container -- its nginx hands the app
  `APP_URL`'s host for exactly `/up`, so kamal-proxy's probe by container name or IP passes and still reports the app's
  real state (500 while a migration is pending or the database is down). `/api/health/scheduler` and every other path
  still need the public Host header. Reverb's container answers `GET /up` on its own port (8080).

## After changing any of these

- [ ] Recreate the containers so they read the new env (`docker compose up -d --force-recreate php queue`),
  and run `php artisan queue:restart`, because workers keep the config they booted with. If config is cached,
  run `php artisan config:cache` too.

## Smoke test after going live

- A link in an email (verification, password reset) opens on the public https host.
- Verifying an email address works (no 403).
- `curl -H 'Host: evil.example' https://<public host>/login` returns 400. (Not `/up`: in the production image `/up`
  answers whatever the Host, by design -- SCRUM-505.)
- The per-address limits key on real client addresses: the `Registration refused` warnings carry different
  `address` values, not one shared value. See `monitoring.md`.
