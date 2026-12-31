# The production image (SCRUM-505, T4)

One image runs every production role. It is provider-agnostic: nothing in it is tied to a host, a cloud or a
database provider. It holds no secrets. Everything environment-specific is given to the container at run time, apart
from the public `VITE_*` values, which are compiled into the JavaScript at build time.

The dev stack (`docker-compose.yml`, `docker/php`, `docker/nginx`, `docker/queue`, `docker/reverb`) is separate and
unchanged. The root `.dockerignore` applies to both builds. The dev image only copies `docker/php/*`, so the ignore
file doesn't affect it.

| File | What it is |
|---|---|
| `Dockerfile` | Multi-stage build: `base` (PHP 8.4-fpm, bookworm, with the extensions), `vendor` (composer 2.8.12, `--no-dev`), `assets` (node 22, `npm ci` + `vite build`), `runtime`. |
| `run` | The entrypoint: role dispatch, the database wait, the `APP_KEY` check, storage checks, `artisan optimize`. |
| `healthcheck` | The image's `HEALTHCHECK`, one check per role. |
| `nginx/nginx.conf` | nginx for the web role. It's ported from `docker/nginx/default.conf` and talks to php-fpm on `127.0.0.1:9000`. |
| `nginx/talktherapy-security-headers.conf` | The security headers, included in the server block and in every location that sets its own headers. |
| `nginx/app-host.conf` | A placeholder for `/tmp/nginx/app-host.conf`, so `nginx -t` works on the image alone. `run` rewrites it at start. |
| `php/talktherapy.ini`, `php/php-fpm.conf` | PHP and php-fpm overrides, on top of `php.ini-production`. |
| `supervisor/web.conf`, `supervisor/worker.conf` | The supervisord programs for the web and worker roles. |
| `supervisor/exit-on-fatal` | The supervisord event listener that stops the container when a program goes FATAL. |

The image runs PHP 8.4 and builds its assets with Node 22 LTS, the same versions as the dev stack and CI (SCRUM-507).

## Build

`VITE_*` values end up in the bundle that every browser downloads, so they are build arguments. Build one image per
environment: staging and production can't share an image. Never pass a secret as a build argument. These are the only
`VITE_*` values `resources/js` reads:

| Build arg | Required | Value |
|---|---|---|
| `VITE_APP_URL` | yes | The public URL, e.g. `https://app.example.com`. Axios's base URL is `<this>/api`. |
| `VITE_REVERB_APP_KEY` | yes | The same value as the runtime `REVERB_APP_KEY`. It's public: browsers send it. |
| `VITE_REVERB_HOST` | yes | The **public** websocket host, e.g. `ws.example.com`. This is not the internal `REVERB_HOST`. |
| `VITE_REVERB_PORT` | no (443) | The **public** port. Decoupled from the internal `REVERB_PORT` (8080). |
| `VITE_REVERB_SCHEME` | no (`https`) | `https` gives `wss://`. |
| `VITE_APP_NAME` | no (`TalkTherapy`) | Page title suffix. |
| `VITE_GOOGLE_API_KEY` | no (empty) | The browser Maps key. It's public, so restrict it by HTTP referrer in Google Cloud. Empty hides the map. |

```bash
docker build -f docker/prod/Dockerfile -t talktherapy:$(git rev-parse HEAD) \
  --build-arg VITE_APP_URL=https://app.example.com \
  --build-arg VITE_REVERB_APP_KEY=<REVERB_APP_KEY> \
  --build-arg VITE_REVERB_HOST=ws.example.com \
  --build-arg VITE_GOOGLE_API_KEY=<browser key> \
  .
```

The build fails if a required argument is missing. Base images are pinned by tag: `php:8.4-fpm-bookworm`,
`composer:2.8.12`, `node:22.24-bookworm-slim`. You can override each one with `--build-arg PHP_IMAGE=...` and so
on, for example to pin a digest in CI.

## Run each role

The container's command picks the role. Every role reads the same env.

| Role | Command | Listens | Health check |
|---|---|---|---|
| `web` (default) | `web` | `:80` (nginx → php-fpm `127.0.0.1:9000`, both under supervisord) | `GET /up` on `:80` returns 200 |
| `reverb` | `reverb` | `:8080` (`REVERB_SERVER_PORT`) | `GET /up` on `:8080` returns 200 (Reverb's own health route, `{"health":"OK"}`) |
| `worker` | `worker` | — | All three supervisord workers are `RUNNING` |
| `scheduler` | `scheduler` | — | The `schedule:work` process is alive |
| `migrate` | `migrate` | — | One-shot: `php artisan migrate --force`, then the container exits |
| anything else | e.g. `php artisan down --retry=60` | — | Healthy. Runs as given, without the role checks. |

```bash
ENV=--env-file=/path/to/production.env      # never baked in
docker run --rm $ENV talktherapy:<sha> migrate
# A new server only, after the first migrate: the first super administrator and the reference data (SCRUM-572). Never
# a seeder. Before it: log_bin_trust_function_creators=1 on MySQL (the migrations' triggers), working mail, and
# TWO_FACTOR_ENABLED=true with TWO_FACTOR_ADMINS_REQUIRED_FROM in the past. Same env file (and --network, if the
# database is a container) as migrate. At a terminal it asks for the password, hidden; record the id it prints.
# Full steps, the scripted variant (--password-stdin) and --recover: "Setting up a new server" in
# documentation/operations/production-checklist.md.
docker run --rm -it $ENV talktherapy:<sha> php artisan talktherapy:bootstrap --username=... --email=... \
  --first-name=... --last-name=... --dob=YYYY-MM-DD
docker run -d $ENV -v /mnt/storage/app:/var/www/html/storage/app -p 80:80 talktherapy:<sha> web
docker run -d $ENV -v /mnt/storage/app:/var/www/html/storage/app --stop-timeout 75 talktherapy:<sha> worker
docker run -d $ENV -v /mnt/storage/app:/var/www/html/storage/app talktherapy:<sha> scheduler   # exactly one
docker run -d $ENV talktherapy:<sha> reverb
```

- **The worker role** runs the same command lines as the dev queue container (`docker/queue/supervisord.conf`), in
  one supervisord:
  - `queue:work --queue=urgent,default --sleep=1 --tries=3 --timeout=60`;
  - `queue:work --queue=urgent --sleep=1 --tries=3 --timeout=60`;
  - `queue:work recordings --queue=recordings --sleep=3 --tries=5 --timeout=600`.

  A crashed worker is restarted in place, up to 10 times (`startretries`) if it keeps dying within 3 s
  (`startsecs`). A short database outage (30 s in the local test) is absorbed that way, and the workers recover by
  themselves. If the retries run out, the worker goes FATAL. The `exit-on-fatal` listener then stops supervisord, and
  the container exits non-zero, so the orchestrator restarts it. The restart goes through the database wait again.
  The web role has the same listener. On stop, each worker gets 70 s to finish its job (`stopwaitsecs`), so give the
  container a stop timeout of **at least 75 s**. A recording copy-in still running after that is killed and retried.
- **Stopping:** the image's stop signal is `SIGTERM`. The base `php:fpm` image sets `SIGQUIT`, which killed the
  scheduler and Reverb outright. In the web role, supervisord passes the stop on to php-fpm and nginx as their
  graceful `QUIT`. php-fpm then lets in-flight requests finish (`process_control_timeout` 30 s) instead of
  answering 502.
- **The scheduler role** must run in **exactly one** container. The scheduler is not part of the worker role, unlike
  in dev.
- **Volumes:** mount `storage/app` (public and private uploads) into `web`, `worker` and `scheduler`. The scheduler
  and queue delete expired private files, so they need the files too. Reverb doesn't need it. The rest of
  `storage/` (compiled views, framework cache) stays inside each container. The volume must be writable by
  `www-data` (uid/gid 33), with private paths not world-readable: owner `33:33`, `ug+rwX,o-rwx`, and setgid on
  directories. This is the same intent as `docker/php/storage-permissions.sh` and `scripts/deploy.sh`. The
  container never changes ownership, because it doesn't run as root. If a directory isn't writable, it refuses to
  start.
- **Port 80 as www-data:** nginx binds `:80` without root. This relies on Docker's default
  `net.ipv4.ip_unprivileged_port_start=0` inside the container's network namespace (Docker 20.10+). It doesn't hold
  with `--network host`. There, either keep bridge networking (Kamal's default) or run with
  `--sysctl net.ipv4.ip_unprivileged_port_start=0`.

### What happens at start

`docker/prod/run`, as `www-data`, with umask `0027`, under `tini`:

1. **Configuration checks. Each failure exits with an error:**
   - `APP_KEY` is empty (a key is never generated);
   - `APP_DEBUG` is on with `APP_ENV=production`;
   - `DB_PORT`, `REVERB_SERVER_PORT` or `PHP_FPM_MAX_CHILDREN` isn't a number.

   An empty `PHP_MEMORY_LIMIT` or `PHP_FPM_MAX_CHILDREN` falls back to the default.

   The app itself also refuses to boot -- so `artisan optimize` below fails and the container exits -- when
   `PAYMENTS_SIMULATED` is on outside `APP_ENV` `local`/`testing`/`staging` or with a live Paystack key (SCRUM-561,
   `AppServiceProvider`). Fix the env and restart the container; it rebuilds its config cache on start.
2. **The database wait:** it waits for a TCP connection to `DB_HOST:DB_PORT` (any host and port, e.g. a managed MySQL
   on 25060) for up to `DB_WAIT_TIMEOUT` seconds (default 60; `0` skips the wait). On timeout it exits non-zero, so
   the orchestrator restarts the container. This only applies when `DB_CONNECTION=mysql`.
3. **Storage:** it creates the `storage/` and `bootstrap/cache` directories it needs, checks they're writable, and
   removes "other" access from `storage`, `storage/app/private` and `storage/logs`.
4. **`php artisan optimize`** (config, events, routes, views) runs for every long-running role on every start, so
   the cached config always matches the container's env and the event cache is always fresh. It doesn't run for
   `migrate`. php-fpm's workers then run with `clear_env = yes`, so `APP_KEY`, `DB_PASSWORD` and the rest of the env
   never reach request-serving processes. The app reads everything from the cached config. If something ever does
   need an env var at request time, pass it by name in `php/php-fpm.conf` (`env[NAME] = $NAME`).
5. **`migrate`** runs `migrate --force --isolated`. The isolation lock lives in the default cache store, so two
   deploy hooks never migrate at once. With `CACHE_STORE=database` that store's lock table is created by the
   migrations themselves. So on a database that doesn't have it yet (the first deploy), `migrate` runs without
   `--isolated` and says so.
6. **Never on boot:** migrations, seeding, `key:generate`, `storage:link`. The `public/storage/*` links are baked
   into the image.

### Logs

Every process logs to the container's stdout/stderr: nginx (access and error), php-fpm (master and worker output),
the workers, the scheduler, Reverb. The image sets `LOG_CHANNEL=stderr`, so the app's own log goes there too.
Override it with a stack that includes `stderr` if needed, but don't use `single` or `daily`: `storage/logs` isn't
on the volume. Rotation is the orchestrator's job (Kamal `logging` `max-size` / `max-file`, T5).

## Environment

Give these to every role at run time (`--env-file`, or Kamal `env` / secrets). The full list of app settings is
`.env.docker.example`, plus the production checklist (`documentation/operations/production-checklist.md`), which
governs each one.

| Variable | Value / note |
|---|---|
| `APP_ENV` | `production` (staging: `staging`). Never `local` or `testing`, because TrustHosts would be off. |
| `APP_KEY` | Secret. Required; the container exits without it. Rotating it changes the payout recipient fingerprints: run `php artisan payouts:backfill-recipient-fingerprints --refresh` afterwards (SCRUM-553, production checklist). |
| `APP_DEBUG` | `false` |
| `APP_URL` | The public https URL. The web role refuses to start without a valid host in it. |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stderr` (the image default) / e.g. `info` |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | The database. The runtime user for every role. The `migrate` role uses the migrator user (T17). |
| `MYSQL_ATTR_SSL_CA` | Optional. The path to the database's CA certificate inside the container. Mount the file as a secret, e.g. `-v /etc/talktherapy/db-ca.pem:/run/secrets/db-ca.pem:ro` with `MYSQL_ATTR_SSL_CA=/run/secrets/db-ca.pem`. |
| `DB_WAIT_TIMEOUT` | Seconds to wait for the database at start (default 60, `0` = no wait). |
| `CACHE_STORE=database`, `CACHE_LIMITER_STORE=scheduler_database`, `SESSION_DRIVER=database`, `SESSION_TABLE=http_sessions`, `SESSION_ENCRYPT=true`, `SCHEDULER_CACHE_STORE=scheduler_database`, `APP_MAINTENANCE_DRIVER=cache`, `APP_MAINTENANCE_STORE=scheduler_database` | The shared stores (SCRUM-504). They're **required** here: every container has its own `storage/framework`. |
| `QUEUE_CONNECTION` | `database` |
| `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Reverb. The key and secret are secrets. The key must match the `VITE_REVERB_APP_KEY` build arg. |
| `REVERB_HOST`, `REVERB_PORT=8080`, `REVERB_SCHEME=http` | Where the app **publishes** to Reverb: the reverb container's internal name, never the public host. |
| `REVERB_SERVER_PORT` | The port the reverb role listens on (default 8080). |
| `REVERB_ALLOWED_ORIGINS` | Optional. The default is `APP_URL`'s host plus `TRUSTED_HOSTS`. |
| `TRUSTED_PROXIES`, `TRUSTED_HOSTS` | See the checklist. `/up` doesn't need `TRUSTED_HOSTS` (below). |
| `FILESYSTEM_DISK` | `public` |
| `PAYMENTS_SIMULATED` | Production: **unset** (or `false`). Staging/testing server: `true` only once SCRUM-561's M2-M6 are merged, otherwise unset. Allowed only with `APP_ENV` `local`/`testing`/`staging` and test (or no) Paystack keys -- anywhere else no container starts (see "What happens at start"). |
| `MAIL_*`, `MAILGUN_*`, `PAYSTACK_*`, video provider, web push (VAPID), Google sign-in, ... | As in `.env.docker.example` and the checklist. |
| `PHP_FPM_MAX_CHILDREN` | php-fpm workers in the web role (default 10). Size it to RAM: up to `PHP_MEMORY_LIMIT` each, usually much less. |
| `PHP_MEMORY_LIMIT` | Default `384M` (the journal PDF export needs at least that). |

## One-off commands after a deploy

Run them in a container of the image, with the role's environment, e.g.
`docker run --rm --env-file <prod env> <image> php artisan ...`:

- **SCRUM-553:** `payouts:backfill-recipient-fingerprints`.
  1. Run it with `--dry-run` first, then for real.
  2. It needs the production `APP_KEY` and the live `PAYSTACK_SECRET_KEY` that created the recipients.
  3. It exits non-zero while any row is skipped; read the counts and re-run it later, until it exits 0 or only
     no-recipient rows remain.
  4. Run it with `--refresh` after an `APP_KEY` rotation.

  Its migrations must have run before `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` is turned on.

## What nginx serves

- **PHP:** only the front controller (`location = /index.php`). Any other `.php` URL returns 404. `HTTP_PROXY` is
  blanked (httpoxy).
- **Dot-files** (`.env`, `.git`, ...) are denied before any other location can match. `.well-known/` stays open.
- **`/storage/` (public uploads):** avatars, covers, logos, and post and how-to images. These are all images; every
  other upload is on a private disk, streamed by the app. Only `jpg`, `jpeg`, `png`, `webp`, `gif` and `avif` are
  served, with `X-Content-Type-Options: nosniff` and
  `Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox`. Anything else
  returns 404, including `.php`, `.svg` and `.html`. Verified: a `.php`, `.svg` or `.html` placed there returns 404.
  HTML renamed to `.png` is served as `image/png` with `nosniff` and the sandbox CSP, so the browser won't run it.
- **Security headers on every response:**
  - `Strict-Transport-Security: max-age=31536000; includeSubDomains`;
  - `X-Content-Type-Options: nosniff`;
  - `X-Frame-Options: DENY`;
  - `Referrer-Policy: strict-origin-when-cross-origin`;
  - `Permissions-Policy: camera=(self), microphone=(self), geolocation=(self)`. Camera and microphone are for
    video sessions. Geolocation is for the in-person place picker, which asks the browser for the user's position.

  Where the app sends its own `Referrer-Policy` (`no-referrer` on the signed-link pages) or `X-Content-Type-Options`,
  the app's value is kept rather than duplicated. The main Content-Security-Policy is left to the app.
- **Timeouts nest:**
  - PHP `max_execution_time` 90 s, for ordinary requests;
  - the data download raises its own limit to 300 s with `set_time_limit(300)`;
  - php-fpm `request_terminate_timeout` 310 s;
  - nginx `fastcgi_read_timeout` 320 s.

  Whatever sits in front (kamal-proxy, Cloudflare) has to allow that too (T5).

## Health checks

- **web:** `GET /up` on port 80. kamal-proxy and other orchestrators probe the container by its own address, so the
  `Host` header is a container name or IP, which TrustHosts (SCRUM-397) answers with a **400**. nginx's
  `location = /up` hands the app `APP_URL`'s host instead, so the probe passes TrustHosts. It still returns the app's
  real state: 200 when the app boots, the database answers and no migration is pending, and 500 otherwise. No app
  code changed, and every other path still refuses unknown hosts. Verified: `/up` with `Host: 172.x.x.x` returns
  200, and `/login` with the same host returns 400.
- **reverb:** `GET /up` on 8080 (Reverb's built-in route). A TCP check on 8080 also works.
- **worker / scheduler:** process checks, through the image's `HEALTHCHECK`. The scheduler's real liveness signal is
  its heartbeat (`/api/health/scheduler`, SCRUM-373), which an external monitor should poll (T9).

## Left to later tickets

- **T5 (Kamal):**
  - `deploy.yml` with the roles above;
  - `proxy` on `app.` (web, `healthcheck: /up`, `forward_headers: true`) and `ws.` (reverb);
  - the `storage/app` volume in web, worker and scheduler, and its one-time ownership;
  - the pre-deploy hook running `migrate` as the migrator user;
  - worker stop timeout of at least 75 s, and scheduler stop handling;
  - post-deploy `queue:restart`, `schedule:interrupt` and `schedule:clear-cache`;
  - maintenance-mode deploys;
  - log rotation;
  - the DB CA file as a secret;
  - Reverb behind kamal-proxy, including the >10-minute socket test;
  - kamal-proxy's `response_timeout` must cover the data download: at least 320 s for the web role. Cloudflare's
    proxy read timeout is lower (about 100-125 s), so check the download's real duration, or stream or queue it;
  - a restart policy that restarts on any exit (`unless-stopped`, Kamal's default), so the exit-on-fatal exits come
    back;
  - documenting `--cap-drop ALL` (plus `NET_BIND_SERVICE` while nginx is on :80), or moving nginx off port 80 so
    no capability or sysctl is needed;
  - `kamal rollback`.
- **T6 (CI):**
  - building per environment with the `VITE_*` args from GitHub Environments;
  - pushing to the registry, tagged with the commit SHA;
  - pinning the base images by digest, and scanning the image;
  - trimming the AWS SDK's unused services (`aws/aws-sdk-php` is about 64 MB of the vendor tree; Composer's
    `Aws\Script\Composer::removeUnusedServices` hook can strip it) to shrink the image;
  - the branch guard;
  - disabling `main.yml` at cut-over.
- **T9 (monitoring):** alert on container restart loops (an exit-on-fatal restart means a worker couldn't stay up),
  and poll the scheduler heartbeat.
- **T11:** Redis/phpredis (not in the image).
- **T12:** S3-compatible storage (not in the image).
