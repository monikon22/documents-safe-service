# syntax=docker/dockerfile:1
#
# Targets: base -> vendor -> assets -> app (production)
#          base -> vendor-dev -> dev (lint, analyse, tests)
#
#   docker build --target app --build-arg APP_REVISION=$(git rev-parse HEAD) .
#
# FrankenPHP (Caddy) is the only HTTP server. The image holds no secrets:
# configuration arrives through environment variables at run time.

ARG PHP_IMAGE=dunglas/frankenphp:1.14.1-php8.6-trixie
ARG NODE_IMAGE=node:26.15.0-alpine
ARG COMPOSER_IMAGE=composer:2.11.2

FROM ${COMPOSER_IMAGE} AS composer-bin

# ---------------------------------------------------------------------------
# base: FrankenPHP, PHP extensions, php.ini, non-root user
# ---------------------------------------------------------------------------
FROM ${PHP_IMAGE} AS base

# opcache is compiled into the image. phpredis does not build on PHP 8.6, the
# application talks to Redis through predis.
RUN install-php-extensions pdo_mysql pcntl sockets zip intl bcmath mbstring

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/app/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"

# Caddy keeps certificates and autosave state under XDG_DATA_HOME and
# XDG_CONFIG_HOME (/data and /config in this image); the app user must own them.
RUN groupadd --gid 1000 app \
    && useradd --uid 1000 --gid app --no-create-home --shell /usr/sbin/nologin app \
    && mkdir -p /data/caddy /config/caddy \
    && chown -R app:app /data /config

# The binary ships with CAP_NET_BIND_SERVICE for ports below 1024. Port 8000
# needs none, and with the capability set the binary cannot start once the
# container drops all capabilities.
RUN setcap -r /usr/local/bin/frankenphp

# The base image probes Caddy's admin API on the default port; this image uses
# /health through Compose instead, and scheduler and worker have no probe.
HEALTHCHECK NONE

WORKDIR /app

# ---------------------------------------------------------------------------
# vendor: production Composer dependencies, cached on the lock file alone
# ---------------------------------------------------------------------------
FROM base AS vendor

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_CACHE_DIR=/composer-cache

COPY composer.json composer.lock ./
RUN --mount=type=bind,from=composer-bin,source=/usr/bin/composer,target=/usr/bin/composer \
    --mount=type=cache,target=/composer-cache \
    composer install --no-dev --no-scripts --prefer-dist --optimize-autoloader \
        --no-interaction --no-progress

# ---------------------------------------------------------------------------
# vendor-dev: all Composer dependencies, cached on the lock file alone. The
# autoloader is generated in the dev stage, once the source is there.
# ---------------------------------------------------------------------------
FROM base AS vendor-dev

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_CACHE_DIR=/composer-cache

COPY composer.json composer.lock ./
RUN --mount=type=bind,from=composer-bin,source=/usr/bin/composer,target=/usr/bin/composer \
    --mount=type=cache,target=/composer-cache \
    composer install --no-scripts --no-autoloader --prefer-dist \
        --no-interaction --no-progress

# ---------------------------------------------------------------------------
# assets: Vite build (Node is not part of the runtime image)
# ---------------------------------------------------------------------------
FROM ${NODE_IMAGE} AS assets

WORKDIR /app
COPY package.json package-lock.json .npmrc ./
RUN --mount=type=cache,target=/root/.npm \
    npm ci --no-audit --no-fund

COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

# ---------------------------------------------------------------------------
# app: production runtime
# ---------------------------------------------------------------------------
FROM base AS app

ARG APP_REVISION=unknown
ARG APP_VERSION=dev

LABEL org.opencontainers.image.title="documents-safe" \
      org.opencontainers.image.description="Documents Safe: Laravel Octane on FrankenPHP" \
      org.opencontainers.image.revision="${APP_REVISION}" \
      org.opencontainers.image.version="${APP_VERSION}"

# The entrypoint names the asset manifest it records after the release.
ENV APP_REVISION=${APP_REVISION} \
    APP_VERSION=${APP_VERSION}

COPY --from=vendor /app/vendor ./vendor
COPY artisan composer.json composer.lock ./
COPY bootstrap ./bootstrap
COPY config ./config
COPY database ./database
# Sample files for the staging seeder; tests/Fixtures/files stays the single source.
COPY tests/Fixtures/files/sample.pdf tests/Fixtures/files/sample.docx ./database/seeders/fixtures/
COPY public ./public
COPY resources ./resources
COPY routes ./routes
COPY app ./app

# Vite output: public/build/manifest.json stays in the image, so every
# container renders the tags of its own build. The hashed files live outside
# the web root; the entrypoint copies them into the shared static-assets
# volume that is mounted on public/build/assets.
COPY --from=assets /app/public/build/manifest.json ./public/build/manifest.json
COPY --from=assets /app/public/build/assets /app/build-assets

# Octane would copy this file into public/ on first start; do it now so the
# source tree can stay read-only for the app user.
RUN mkdir -p public/build/assets storage/app/private storage/logs \
        storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/framework/testing bootstrap/cache \
    && cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/frankenphp-worker.php

# Final autoloader and package discovery without dev packages. Composer is
# bind-mounted for this step only and does not stay in the image.
RUN --mount=type=bind,from=composer-bin,source=/usr/bin/composer,target=/usr/bin/composer \
    composer dump-autoload --classmap-authoritative --no-dev --no-interaction

# Code is owned by root. Only the places the application writes to belong to
# app, including the mount points of the named volumes (a new volume copies
# the ownership of the directory it covers).
RUN chown -R app:app storage bootstrap/cache public/build/assets

COPY docker/app/Caddyfile /etc/frankenphp/Caddyfile
COPY --chmod=0755 docker/app/docker-entrypoint /usr/local/bin/docker-entrypoint

USER app
EXPOSE 8000

# Octane's wrapper (PID 1 after the entrypoint) traps SIGTERM and asks Caddy to
# stop through the admin API; Caddy then waits up to grace_period (25s) for
# running requests, so uploads in flight finish during a rollout.
STOPSIGNAL SIGTERM

ENTRYPOINT ["/usr/local/bin/docker-entrypoint"]
# sh -c expands the variables; exec keeps PHP as the process that gets the
# signal. --log-level makes Octane pass the server's JSON log through.
CMD ["sh", "-c", "exec php artisan octane:frankenphp --host=0.0.0.0 --port=8000 --admin-host=127.0.0.1 --admin-port=2019 --workers=${OCTANE_WORKERS:-4} --max-requests=${OCTANE_MAX_REQUESTS:-500} --caddyfile=/etc/frankenphp/Caddyfile --log-level=${CADDY_LOG_LEVEL:-INFO}"]

# ---------------------------------------------------------------------------
# dev: the code of `app` plus dev dependencies and tests, for lint, analyse
# and phpunit. It does not build on `app`: the dependency layer (vendor-dev)
# depends on the lock file only, so a change to the code rebuilds just the
# COPY and autoload layers below.
# ---------------------------------------------------------------------------
FROM base AS dev

ARG APP_REVISION=unknown
ARG APP_VERSION=dev
ENV APP_REVISION=${APP_REVISION} \
    APP_VERSION=${APP_VERSION} \
    COMPOSER_ALLOW_SUPERUSER=1

COPY --from=vendor-dev /app/vendor ./vendor
COPY artisan composer.json composer.lock ./
COPY bootstrap ./bootstrap
COPY config ./config
COPY database ./database
# Sample files for the staging seeder; tests/Fixtures/files stays the single source.
COPY tests/Fixtures/files/sample.pdf tests/Fixtures/files/sample.docx ./database/seeders/fixtures/
COPY public ./public
COPY resources ./resources
COPY routes ./routes
COPY app ./app
COPY tests ./tests
COPY phpunit.xml phpstan.neon pint.json ./

# An empty .env keeps PHPUnit from reporting dotenv's suppressed "file not
# found" notice as a warning in every test. Real configuration comes from the
# container environment.
RUN mkdir -p storage/app/private storage/logs storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/framework/testing \
        bootstrap/cache \
    && touch .env

# Autoloader (with the test classes) and package discovery, as the dev
# packages are installed.
RUN --mount=type=bind,from=composer-bin,source=/usr/bin/composer,target=/usr/bin/composer \
    composer dump-autoload --no-interaction

RUN chown -R app:app storage bootstrap/cache \
    && chown app:app /app

COPY --chmod=0755 docker/app/docker-entrypoint /usr/local/bin/docker-entrypoint

USER app
ENTRYPOINT ["/usr/local/bin/docker-entrypoint"]
