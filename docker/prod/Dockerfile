# syntax=docker/dockerfile:1
#
# SCRUM-505 (T4): the production image. One image for every role -- web, reverb, worker, scheduler, migrate --
# picked by the container's command (docker/prod/run). Provider-agnostic: nothing host-specific is baked in, and no
# secrets: the env (APP_KEY, DB_*, ...) is given to the container at run time. See docker/prod/README.md.
#
#   docker build -f docker/prod/Dockerfile \
#     --build-arg VITE_APP_URL=https://app.example.com --build-arg VITE_REVERB_HOST=ws.example.com ... \
#     -t talktherapy:<sha> .
#
# The dev stack (docker-compose.yml, docker/php/Dockerfile) is separate and unaffected.

ARG PHP_IMAGE=php:8.2-fpm-bookworm
ARG COMPOSER_IMAGE=composer:2.8.12
ARG NODE_IMAGE=node:20.19-bookworm-slim

FROM ${COMPOSER_IMAGE} AS composer-bin

# ---------------------------------------------------------------------------------------------------------------------
# base: PHP 8.2 (the dev image's version) with the extensions the app needs. Both the composer stage and the runtime
# build on it, so composer's platform check runs against the real extension set.
# ---------------------------------------------------------------------------------------------------------------------
FROM ${PHP_IMAGE} AS base

# Already compiled into the official image: ctype, curl, dom, fileinfo, filter, hash, iconv, json, libxml, mbstring,
# openssl, pcre, session, simplexml, sodium, tokenizer. Added here:
#   pdo_mysql; gd (dompdf images); intl; zip; bcmath; pcntl (queue:work --timeout); opcache.
# Not added: exif (nothing calls it), sockets (Reverb uses react/socket's stream_select), redis (not used, T11).
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libfreetype6 libfreetype6-dev libjpeg62-turbo libjpeg62-turbo-dev libpng16-16 libpng-dev \
        libicu72 libicu-dev libzip4 libzip-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql gd intl zip bcmath pcntl opcache; \
    apt-get purge -y --auto-remove libfreetype6-dev libjpeg62-turbo-dev libpng-dev libicu-dev libzip-dev; \
    rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

# ---------------------------------------------------------------------------------------------------------------------
# vendor: production composer dependencies (no dev packages), with the pinned composer binary.
# ---------------------------------------------------------------------------------------------------------------------
FROM base AS vendor

RUN set -eux; apt-get update; apt-get install -y --no-install-recommends git unzip; rm -rf /var/lib/apt/lists/*
COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1

# Dependencies first (cached until composer.json/lock change); scripts need the app, so they run after the COPY below.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

COPY . .
# The classmap needs the code in place. package:discover (the post-autoload-dump script) writes
# bootstrap/cache/packages.php and services.php for the production package set; it needs no .env or APP_KEY.
RUN set -eux; \
    mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs; \
    composer dump-autoload --no-dev --optimize --no-scripts; \
    php artisan package:discover --ansi; \
    composer check-platform-reqs --no-dev

# ---------------------------------------------------------------------------------------------------------------------
# assets: the Vite build. VITE_* values are compiled into the JavaScript, so they are build arguments and the image is
# built per environment (staging and production differ). They are public by nature (they ship to every browser):
# never pass a secret here. Only these are read by resources/js (import.meta.env.VITE_*).
# ---------------------------------------------------------------------------------------------------------------------
FROM ${NODE_IMAGE} AS assets

ARG VITE_APP_NAME=TalkTherapy
ARG VITE_APP_URL
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https
ARG VITE_GOOGLE_API_KEY=

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY vite.config.js postcss.config.js tailwind.config.js jsconfig.json ./
COPY resources ./resources
COPY lang ./lang
# Tailwind scans the pagination views; app.js imports Ziggy's Vue plugin from vendor/.
COPY --from=vendor /var/www/html/vendor/laravel/framework/src/Illuminate/Pagination/resources/views \
     ./vendor/laravel/framework/src/Illuminate/Pagination/resources/views
COPY --from=vendor /var/www/html/vendor/tightenco/ziggy ./vendor/tightenco/ziggy
RUN set -eu; \
    : "${VITE_APP_URL:?build arg VITE_APP_URL is required (the public https URL)}"; \
    : "${VITE_REVERB_APP_KEY:?build arg VITE_REVERB_APP_KEY is required (REVERB_APP_KEY)}"; \
    : "${VITE_REVERB_HOST:?build arg VITE_REVERB_HOST is required (the public websocket host, e.g. ws.example.com)}"; \
    npm run build

# ---------------------------------------------------------------------------------------------------------------------
# runtime
# ---------------------------------------------------------------------------------------------------------------------
FROM base AS runtime

# Kamal requires this label on the images it deploys.
LABEL service="talktherapy"
# The php:fpm base sets SIGQUIT (php-fpm's graceful stop). Every role here runs under tini -> docker/prod/run, where QUIT
# killed the scheduler and Reverb outright (exit 131). TERM stops them cleanly; supervisord still sends QUIT to php-fpm
# and nginx itself (supervisor/web.conf).
STOPSIGNAL SIGTERM

# nginx and supervisord for the web role (supervisord also runs the worker role's three workers); tini as PID 1 so
# signals reach the role's process and its children are reaped; curl for the health checks.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends nginx supervisor tini curl; \
    rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled /etc/nginx/sites-available /etc/nginx/conf.d/*; \
    rm -f /usr/local/etc/php-fpm.d/www.conf /usr/local/etc/php-fpm.d/zz-docker.conf /usr/local/etc/php-fpm.d/docker.conf

# php.ini-production as the base, then our overrides.
RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini
COPY docker/prod/php/talktherapy.ini /usr/local/etc/php/conf.d/zz-talktherapy.ini
COPY docker/prod/php/php-fpm.conf /usr/local/etc/php-fpm.d/zz-talktherapy.conf
COPY docker/prod/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/prod/nginx/talktherapy-security-headers.conf /etc/nginx/talktherapy-security-headers.conf
COPY docker/prod/supervisor/web.conf docker/prod/supervisor/worker.conf /etc/talktherapy/supervisor/
COPY --chmod=0755 docker/prod/supervisor/exit-on-fatal /usr/local/bin/talktherapy-exit-on-fatal
COPY --chmod=0755 docker/prod/run /usr/local/bin/talktherapy
COPY --chmod=0755 docker/prod/healthcheck /usr/local/bin/talktherapy-healthcheck

# The code: root-owned (COPY's default) and read-only to the app. Only storage/ and bootstrap/cache are writable (by www-data).
COPY --from=vendor /var/www/html /var/www/html
COPY --from=assets /app/public/build /var/www/html/public/build

# storage/ comes from the build context without its contents (.dockerignore); recreate the skeleton. In production
# storage/app is a mounted volume, and docker/prod/run re-creates what's missing there at start.
# public/storage/*: the per-directory links from config/filesystems.php 'links' (what `storage:link` makes), pointing
# into storage/app/public -- dangling until the volume has those directories, which uploads create.
# The base image leaves /var/www/html at mode 1777 (www-data could create a .env there), and Debian's nginx package
# drops its default page in it.
RUN set -eux; \
    cd /var/www/html; \
    rm -rf storage public/storage public/hot; \
    mkdir -p storage/app/public storage/app/private storage/framework/cache/data storage/framework/sessions \
             storage/framework/views storage/logs public/storage; \
    for d in avatars covers others logos; do ln -s /var/www/html/storage/app/public/$d public/storage/$d; done; \
    rm -f index.nginx-debian.html; \
    chown root:root /var/www/html; chmod 0755 /var/www/html; \
    chown -R www-data:www-data storage bootstrap/cache; \
    chmod -R u=rwX,g=rX,o= storage bootstrap/cache; \
    find storage -type d -exec chmod g+s {} +; \
    mkdir -p /tmp/nginx; chown www-data:www-data /tmp/nginx

# A placeholder so `nginx -t` works on the image alone; docker/prod/run rewrites it with APP_URL's host at start.
COPY --chown=www-data:www-data docker/prod/nginx/app-host.conf /tmp/nginx/app-host.conf

ENV PHP_MEMORY_LIMIT=384M \
    PHP_FPM_MAX_CHILDREN=10 \
    LOG_CHANNEL=stderr

USER www-data

# web (nginx) listens on 80; reverb on 8080. Binding :80 as www-data relies on Docker's default
# net.ipv4.ip_unprivileged_port_start=0 in the container's network namespace (Docker 20.10+); see README.
EXPOSE 80 8080

HEALTHCHECK --interval=15s --timeout=5s --start-period=60s --retries=3 CMD ["/usr/local/bin/talktherapy-healthcheck"]

ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/talktherapy"]
CMD ["web"]
