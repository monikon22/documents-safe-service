# Stage 02: Runtime infrastructure (draft)

## Implemented functionality

- **Dockerfile** with the targets `base`, `vendor`, `assets`, `app`, `dev` (plus a small `composer-bin` alias stage that only supplies the pinned `composer:2.11.2` binary).
  - `base`: `dunglas/frankenphp:1.14.1-php8.6-trixie`, extensions `pdo_mysql pcntl sockets zip intl bcmath mbstring` (opcache is built in, no phpredis), `php.ini-production` plus `docker/app/php.ini` as `conf.d/zz-app.ini`, user and group `app` (1000), writable `/data` and `/config` for Caddy.
  - `vendor`: `composer install --no-dev --no-scripts --prefer-dist --optimize-autoloader` from `composer.json` and `composer.lock` only, with a BuildKit cache mount.
  - `assets`: `node:26.15.0-alpine`, `npm ci` (cache mount), then `vite build`.
  - `app`: source, vendor, `public/build/manifest.json`; hashed files sit in `/app/build-assets/`; `composer dump-autoload --classmap-authoritative --no-dev` (Composer is bind-mounted for that step only, so it is not in the image); `storage`, `bootstrap/cache` and `public/build/assets` belong to `app`, the code stays root-owned; `USER app`; exec-form `ENTRYPOINT` and `CMD`; OCI labels `revision` and `version` from the build args `APP_REVISION` / `APP_VERSION`.
  - `dev`: `app` plus `composer install` with dev packages, `tests/`, `phpunit.xml`, `phpstan.neon`, `pint.json`. Used by lint, static analysis and tests, no bind mount.
- **`.dockerignore`** drops `.git`, every `.env*`, `vendor`, `node_modules`, `public/build`, `storage`, `bootstrap/cache/*.php`, `decisions`, scripts, compose files and so on. No env file can enter an image.
- **`docker/app/`**: `Caddyfile`, `docker-entrypoint`, `php.ini`.
- **`GET /health`** (`HealthController`, route name `health`): `{status, checks:{database, redis, storage}}`, 200 or 503. RabbitMQ is not checked. Failures are logged and never appear in the response. Database timeout `DB_CONNECT_TIMEOUT` (5 s) and Redis `timeout`/`read_write_timeout` (2 s / 5 s) were added to `config/database.php`.
- **Compose**: `docker-compose.yml` (production stack), `docker-compose.staging.yml` (init, Mailpit, host ports, MySQL init script), `docker-compose.test.yml` (`tests` service).
- **Env templates**: `.env.example` (production), `.env.staging` (ready to use), `scripts/ensure-app-key.sh`.
- **Makefile and scripts**: `help, staging, staging-build, staging-deploy, staging-stop, staging-logs, staging-status, staging-migrate, staging-seed, test, test-unit, test-integration, lint, analyse, ci`, plus `staging-key` and `staging-destroy`. Helpers: `scripts/compose.sh`, `scripts/run-tests.sh`, `scripts/staging-urls.sh`, `scripts/lib.sh`, `scripts/ensure-app-key.sh`.
- **Seeders**: `StagingSeeder` (no-op until the document schema exists); `DatabaseSeeder` calls it only when the environment is not `production`.
- **Tests**: `tests/Feature/HealthEndpointTest.php` (200, and 503 for Redis, database and storage failures, no cookie set).

## Decisions and rationale

### HTTP server start: `octane:frankenphp --caddyfile=...`

The container runs `php artisan octane:frankenphp --host=0.0.0.0 --port=8000 --admin-host=127.0.0.1 --admin-port=2019 --workers=$OCTANE_WORKERS --max-requests=$OCTANE_MAX_REQUESTS --caddyfile=/etc/frankenphp/Caddyfile --log-level=$CADDY_LOG_LEVEL` (through `sh -c exec`, because exec-form `CMD` does not expand variables). Octane finds `/usr/local/bin/frankenphp` on `PATH`, so it never tries to download a binary; `public/frankenphp-worker.php` is copied from Octane's stub at build time.

Why `--log-level` is always passed: the wrapper discards the server's stdout and re-renders stderr, unless `--log-level` is given, in which case it forwards stderr unchanged. The Caddyfile therefore logs to stderr, and every line shows up as JSON in `docker logs`.

History: the first Dockerfile (commit `177625b`) started `frankenphp run` directly, and its commit message says the wrapper cuts uploads off. That claim came from a confounded test (the container had a 1 s stop timeout, which broke the direct start in the same way) and is wrong. The fair test of the wrapper, a throttled 3 MB upload plus `docker stop -t 30` or `docker kill -s TERM`: the upload finished (`http=404`, 5.9 s), exit code 0. Octane's signal handler waits for the admin `/stop` call, which only returns after Caddy has drained, and exits afterwards. The direct start was therefore reverted to Octane's command (see the commits table).

### Stop signal and grace periods

`STOPSIGNAL SIGTERM`. Octane's wrapper traps it, posts to the admin API (`127.0.0.1:2019`), and Caddy stops accepting connections and waits up to `grace_period 25s` for running requests. The wrapper's call to `/stop` uses Laravel's default 30 s HTTP timeout, so the grace period has to stay below that. `stop_grace_period: 35s` for `app` leaves slack on top. `queue-worker` gets 70 s (job timeout 60 s), `scheduler` 20 s. `init: true` (tini) is set for all PHP services so SIGTERM reaches the process in a defined way, and `schedule:work` does not hang until SIGKILL.

Note: on this Docker Desktop a container created by plain `docker run` got a stop timeout of 1 s, so graceful-stop tests must go through Compose (it applies `stop_grace_period`) or `docker stop -t 30`.

### Caddyfile

- `auto_https off`, plain HTTP on `:8000` (`CADDY_SERVER_SERVER_NAME` from Octane), admin API on `127.0.0.1:2019` only (Octane stops the server through it).
- Timeouts: `read_header 10s`, `read_body 2m`, `write 2m`, `idle 2m` (above Traefik's 90 s idle timeout).
- `request_body max_size {$CADDY_MAX_BODY_SIZE}`; larger bodies get 413 before PHP sees them.
- `encode zstd gzip`.
- Static files come straight from `public/` through `php_server`; everything else goes to the worker script.
- Denied with 404: any path segment starting with a dot (except `/.well-known/`), and any `*.php` path (`/index.php`, `/frankenphp-worker.php`, `/x.php/y`). Only `public/` is the root, so `composer.json`, `.env`, `vendor` and friends do not exist as URLs at all.
- `/build/assets/*` gets `Cache-Control: public, max-age=31536000, immutable` only when the file exists (`file` matcher). During a rollout a missing hashed file answers 404 with `no-cache, private`, so a 404 is never cached as immutable. Laravel responses keep their own `no-cache, private`.
- `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`.
- JSON access log (`/up` and `/health` are skipped) and server messages on stderr, level `CADDY_LOG_LEVEL` (default INFO), forwarded by Octane's wrapper to the container's stdout. Checked: every line of `docker compose logs app` parses as JSON.
- `grace_period 25s`.

### Upload limits

`UPLOAD_MAX_BYTES` stays the only setting. The entrypoint derives and exports:

| Variable | Value | Note |
|---|---|---|
| `PHP_UPLOAD_MAX_FILESIZE` | bytes + 1 MiB | |
| `PHP_POST_MAX_SIZE` | bytes + 2 MiB | |
| `CADDY_MAX_BODY_SIZE` | bytes + 2 MiB | |

`php.ini` uses `${PHP_UPLOAD_MAX_FILESIZE:-11534336}` and `${PHP_POST_MAX_SIZE:-12582912}`; the fallbacks cover processes that skip the entrypoint (`docker compose exec`, build steps). Deviation from the literal task text: PHP gets 1 MiB of headroom instead of exactly the limit, so a file just over the limit reaches Laravel and gets the normal validation message instead of PHP's bare "failed to upload". Anything beyond +2 MiB is stopped by Caddy with 413. The entrypoint rejects a non-numeric or zero `UPLOAD_MAX_BYTES` (exit 64).

### Asset sync (plan 3.9)

The image keeps the hashed files in `/app/build-assets/` and `public/build/manifest.json` inside the image. `static-assets` is mounted on `public/build/assets` for `app` only. With `ASSET_SYNC=true` (set only on `app`) the entrypoint, under `flock`:

1. records the image manifest as `.manifests/<APP_REVISION>-<first 12 hex of the manifest sha256>.json` (written first through a temporary name, `touch`ed when it already exists);
2. copies each asset that is not yet in the volume, through a temporary name and `mv` (no overwrite, never a half-written file);
3. keeps the newest `ASSET_RETAIN_RELEASES` manifests (by mtime) plus the current one, deletes older manifests, then deletes every top-level asset file no kept manifest references. If the kept manifests reference nothing (parse problem, empty build) it skips pruning.

Deviation: the manifest key contains a digest of the manifest. With the git revision alone, a rebuild of the same (dirty) revision with different assets would overwrite the record of the old build and the old files would be pruned; the asset-transition check below depends on this. Manifest paths are read with `grep -o '"assets/[^"]*"'`, which covers `file`, `css` and `assets` entries and needs no `jq`. A shell loop with a test replaces `cp -n`: its exit status for skipped files differs between coreutils versions. Dotfiles (`.manifests`, `.sync.lock`) are not served (404).

### Image details worth knowing

- `setcap -r /usr/local/bin/frankenphp`: the binary ships with `CAP_NET_BIND_SERVICE`; with `cap_drop: ALL` the kernel refuses to exec it ("Operation not permitted"). We bind 8000, so the capability is not needed.
- `HEALTHCHECK NONE`: the base image probes Caddy's admin metrics endpoint, which this setup does not serve (the first run showed scheduler and worker unhealthy, which made `up --wait` fail). Only `app` has a health check (in Compose).
- No `config:cache` at build time: it would bake build-time defaults into the image.
- The `dev` image gets an empty `.env` and a writable `/app` so PHPUnit does not report dotenv's suppressed "file not found" as a warning in every test and can write its result cache.
- `public/storage` does not exist, so `/storage/...` is not a static path. Today Laravel answers `/storage/app/private/probe` with 403 (the skeleton's `serve => true` route of the local disk); see limitations.

### Compose and env

- **Env mechanism.** One file feeds both Compose interpolation (`--env-file`) and the containers (`env_file: path: ${APP_ENV_FILE:-.env}`). `.env.staging` contains `APP_ENV_FILE=.env.staging` and `APP_ENV_FILE_LOCAL=.env.staging.local`, so the documented plain `docker compose --env-file .env.staging ...` works. `scripts/compose.sh` also exports both variables (shell wins over file) and adds the companion file as a second `--env-file`. Both `env_file` entries are `required: false` so `config -q` works on a fresh checkout (a first version with a required file failed there); `compose.sh` is where a missing env file is reported. Env templates contain no `${...}` and no `$`, because Compose would interpolate them.
- **APP_KEY.** Staging: `ensure-app-key.sh .env.staging` writes `APP_KEY=base64:...` into `.env.staging.local` (umask 077, ignored by `.env.*.local`). Production: fills an empty `APP_KEY=` line in `.env` in place (temporary file and `mv`). It looks in both files first and never replaces a key; it never prints the key (`openssl rand -base64 32`). `.env.local` is also ignored now.
- **`APP_REVISION` / `APP_VERSION`** are build args from the shell (`compose.sh` fills the revision with `git describe --always --dirty`), not env-file entries: an env-file entry would be passed into the container and override the revision baked into the image.
- **Production env check.** `compose.sh production` fails on missing `.env` and on any variable still containing `CHANGE_ME` (names only, no values).
- **Hardening.** `cap_drop: [ALL]`, `no-new-privileges`, `init: true`, json-file logs with rotation (10 MB x 5) for all PHP services, RabbitMQ, MySQL, Redis, Mailpit.
- **MySQL.** `mysql:9.7.4`, `utf8mb4` / `utf8mb4_0900_ai_ci` (also `DB_COLLATION` for Laravel). Health check logs in over TCP (`-h 127.0.0.1`) as the application user and runs `SELECT 1`; the temporary server used for init scripts has networking off, so `init` cannot race it.
- **Redis.** `redis:8.12.2-alpine`, `--appendonly yes`, password from the environment (the container refuses to start with an empty one). Health check `REDISCLI_AUTH=... redis-cli ping | grep -q PONG` (`redis-cli` exits 0 on NOAUTH).
- **RabbitMQ.** Fixed `hostname: rabbitmq` (node data is keyed by hostname), `check_running` health check, UI published only in staging on `127.0.0.1`.
- **depends_on** on `mysql` / `redis` uses `required: false`; checked with and without the profile.
- **Queue worker.** Consuming a missing queue fails (`NOT_FOUND - no queue 'notifications'`, observed). The command therefore runs `rabbitmq:queue-declare "$RABBITMQ_QUEUE" rabbitmq` (idempotent: "Queue already exists" is only a warning) before `rabbitmq:consume`. Stage 04 owns the real declaration (dead-letter queue).
- **`init`.** Waits for a healthy MySQL, runs `migrate --force` then `db:seed --class=StagingSeeder --force`. `app`, `scheduler`, `queue-worker` depend on `service_completed_successfully`. `up -d --wait` handles an exited one-shot service fine for the whole stack; it fails (`init exited (0)`) when `init` is the only service named, so `make staging-deploy` does not use that form.
- **Tests container.** `tests` (profile `tests`, image `documents-safe-dev:local`) loads the staging env and overrides: `APP_ENV=testing`, `DB_CONNECTION=mysql`, `DB_DATABASE=documents_test`, `REDIS_DB=15`, `REDIS_CACHE_DB=15`, `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`, `TESTING_ENDPOINTS_ENABLED=false` (phpunit's env defaults use `force="false"`, so these win; the endpoints override keeps Stage 01's `ConfigurationTest` valid). `lint`, `analyse` and `test-unit` use `run --no-deps`; `test-integration` starts MySQL, Redis and RabbitMQ and repeats the `documents_test` creation and grant idempotently (the init script only runs for a new `mysql-data` volume). The grant uses `DB_USERNAME` from the env file.
- **`make staging-deploy`** rebuilds and recreates every container (`up -d --wait --force-recreate`); volumes stay. In practice `make staging` already recreates `app` and `init` on each run, because every build produces a new image manifest; `init` therefore runs migrations and the (idempotent) seeder again each time.
- **`make staging-stop`** is `down` (volumes kept); `staging-destroy` adds `-v`.

### Octane hygiene

- `app/` holds only the framework skeleton (`AppServiceProvider` is empty); no singletons, static properties or request state. The only request-adjacent code, `HealthController`, is stateless.
- `config/octane.php` was not touched: `Octane::prepareApplicationForNextOperation()` / `prepareApplicationForNextRequest()` listeners, flush listeners and `max_requests` are as Stage 01 left them. Database and Redis connections are not held across a broken link: while MySQL and Redis were stopped and started again, the long-running worker answered `/health` 503 and then 200 again without a restart (see validation).
- Worker settings: `OCTANE_WORKERS` (default 4 in `.env.example`, 2 in `.env.staging`, `auto` allowed) is passed as `--workers`, which becomes the `num` directive of the Caddy `worker` block; `OCTANE_MAX_REQUESTS` (500) is Octane's `--max-requests`, which reaches the worker script as `MAX_REQUESTS`, which exits after that many requests and is restarted by FrankenPHP. Octane passes `config('octane.max_execution_time', 30)` as `REQUEST_MAX_EXECUTION_TIME`. Each worker holds a booted copy of the application (not measured here; `.env.example` assumes roughly 50-100 MB), so size `OCTANE_WORKERS` to the memory available.

## Modified components

New: `Dockerfile`, `.dockerignore`, `docker/app/{Caddyfile,docker-entrypoint,php.ini}`, `docker/mysql/init/01-test-database.sql`, `docker-compose.yml`, `docker-compose.staging.yml`, `docker-compose.test.yml`, `.env.staging`, `Makefile`, `scripts/{compose,ensure-app-key,lib,run-tests,staging-urls}.sh`, `app/Http/Controllers/HealthController.php`, `database/seeders/StagingSeeder.php`, `tests/Feature/HealthEndpointTest.php`.
Changed: `.env.example` (rewritten), `.gitignore` (`.env.local`), `bootstrap/app.php` (`/health` route), `config/database.php` (timeouts), `database/seeders/DatabaseSeeder.php`.

## Validation

Environment: Windows host, Docker Desktop 29.4.3, Compose v5.1.4, GNU Make 4.3 in WSL Debian. `make` runs as `wsl -d Debian -- bash -lc 'cd "/mnt/d/Projects/Intellij Idea/documents-safe-service" && make <target>'`.

### Compose configuration (clean `git worktree` of the committed tree, no `.env`)

```
docker compose --env-file .env.example -f docker-compose.yml config -q                                  -> exit 0
COMPOSE_PROFILES=internal-dbs docker compose --env-file .env.example -f docker-compose.yml config -q   -> exit 0
docker compose --env-file .env.staging -f docker-compose.yml -f docker-compose.staging.yml config -q    -> exit 0
docker compose --env-file .env.staging -f docker-compose.yml -f docker-compose.staging.yml -f docker-compose.test.yml config -q -> exit 0
```
Services: default `app queue-worker rabbitmq scheduler`; with `internal-dbs` plus `mysql redis`; staging adds `init mailpit`. Exactly one service has `build:`; production `app` has no `ports` and no `container_name`. `make staging-build` without `.env.staging` stops with a clear message. `scripts/compose.sh production config -q` stops on a missing `.env` and on `CHANGE_ME` placeholders (names only).

### `make staging` from a clean state

```
bash scripts/compose.sh staging down -v --remove-orphans      # volumes removed
make staging                                                  # exit 0
```
Build output contains one `Image documents-safe-app:staging Building` / `Built`. `init` started once and exited 0; app, mysql, redis, rabbitmq, mailpit healthy, scheduler and queue-worker running. Printed: `Application: http://127.0.0.1:8080`, `Mailpit UI: http://127.0.0.1:8025`, `RabbitMQ UI: http://127.0.0.1:15672`. MySQL has `documents` and `documents_test`, and the user has grants on both.

### HTTP checks (staging stack, from WSL)

| Request | Result |
|---|---|
| `GET /` | 200, `Cache-Control: no-cache, private`, `Server: FrankenPHP Caddy` |
| `GET /up` | 200 |
| `GET /health` | 200, `{"status":"ok","checks":{"database":"ok","redis":"ok","storage":"ok"}}`, `Cache-Control: no-store, private`, no cookie |
| `GET /build/assets/app-*.js` with `Accept-Encoding: gzip` | 200, `Cache-Control: public, max-age=31536000, immutable`, `Content-Encoding: gzip` (159365 -> 53359 bytes) |
| `GET /build/assets/nope.js` | 404, `no-cache, private` |
| `/.env`, `/composer.json`, `/.git/config`, `/vendor/autoload.php`, `/index.php`, `/frankenphp-worker.php`, `/build/assets/.manifests/x.json` | 404 |
| `--path-as-is` `/../.env`, `/%2e%2e/.env`, `/..%2f.env`, `/build/../../.env`, `/../composer.json`, `/build/%2e%2e/%2e%2e/composer.json` | 404 |
| `/storage/app/private/probe` | 403 (Laravel's local-disk route, no file served) |
| process list in `app` | PID 1 `docker-init`, PID 7 `php artisan octane:frankenphp ...` (Octane wrapper), PID 42 `frankenphp run -c /etc/frankenphp/Caddyfile`; user `app` (1000) |

### Upload limits

`docker compose exec app /usr/local/bin/docker-entrypoint php -i | grep -E '^(upload_max_filesize|post_max_size)'` -> `post_max_size => 12582912`, `upload_max_filesize => 11534336` (default `UPLOAD_MAX_BYTES=10485760`). Because these equal the php.ini fallbacks, it was repeated with a non-default value: `docker run --rm -e UPLOAD_MAX_BYTES=1048576 documents-safe-app:staging php -i` -> `post_max_size => 3145728`, `upload_max_filesize => 2097152`. The 14 MB request below is rejected by the Caddy limit derived from the same value. Multipart requests: 1 KB -> 404 (no route yet, reached Laravel), 11 MB -> 404 (reached Laravel), 14 MB -> 413 from Caddy; a chunked 14 MB body -> 413. `/health` answered 200 right after, so the worker was not affected.

### Health with failing dependencies

`compose stop redis` -> `/health` 503 `{"status":"unavailable","checks":{"database":"ok","redis":"fail","storage":"ok"}}`, `/up` still 200; `compose start redis` -> 200 again (about 8 s). `compose stop mysql` -> 503 with `database: fail`; after `start` -> 200. The worker was not restarted. The log has `Health check failed.` entries with the exception; the response contains no host names or messages.

### Graceful stop

3 MB multipart upload throttled to 500 KB/s, `bash scripts/compose.sh staging stop app` after 2 s: the upload completed (`http=404`, 5.9 s), `app` exited 0 after 4.1 s. Also checked with the bare image (`docker stop -t 30` and `docker kill -s TERM`): same result. A `restart` of `app` (stale Octane state file in the container) came back healthy.

### Asset transition

1. `echo '.asset-transition-probe { color: #123456; }' >> resources/css/app.css` (not committed), `make staging-deploy`.
2. Volume listing: `app-BbRluUcX.css`, `app-BcdKmxTy.css`, `app-DgNAE5od.js`; manifests `a3c9c9c9b912-dirty-bd58f8346bb4.json` and `...-70ed4cdc4609.json` (same git revision, different content). `public/build/manifest.json` of the new container references only the new CSS; both CSS files returned 200 with the immutable header; the page links the new one.
3. Prune: `docker-entrypoint` run with `ASSET_RETAIN_RELEASES=1` kept only the current CSS/JS and manifest (`pruned=1`); a restart of `app` with a populated volume worked (no `cp -n` exit-status problem).
4. CSS restored (`git status` clean for `resources/`), `make staging-deploy` again: old and new files present, `/health` 200.

### Storage persistence

`exec app sh -c 'echo x > storage/app/private/probe'`, `up -d --force-recreate --wait app`, file still there with content `x`; then removed.

### Make targets

```
make lint              -> pint PASS, 35 files, exit 0
make analyse           -> phpstan [OK] No errors, exit 0
make test-unit         -> 1 passed, exit 0
make test-integration  -> 12 passed (51 assertions), exit 0   (Feature + Integration on MySQL documents_test)
make ci                -> exit 0
make staging-migrate   -> "Nothing to migrate." ; make staging-seed -> StagingSeeder DONE
make help              -> lists all targets
```
First `make lint` failed on `fully_qualified_strict_types` (fixed); first `test-integration` failed on two Stage 01 assertions that the test container's env had changed (`RABBITMQ_QUEUE`, `TESTING_ENDPOINTS_ENABLED`); the `RABBITMQ_QUEUE` override was removed and the endpoint flag is forced to false in the `tests` service.

The whole sequence (`down -v`, `make staging`, HTTP checks, graceful stop, `make ci`) was rerun after switching back to `octane:frankenphp`: `make staging` exit 0 with one image build and one init start, `make ci` exit 0 (same results as above), no "Caddyfile input is not formatted" warning, 17 of 17 log lines valid JSON. `make staging-stop` was run at the end; volumes remain.

## Commits

| Hash | Subject |
|---|---|
| `177625b` | build(docker): add multi-stage Dockerfile for FrankenPHP app |
| `1b47cf9` | feat(health): add readiness endpoint |
| `916469b` | feat(seed): add staging seeder stub |
| `b191354` | build(compose): add production stack with internal-dbs profile |
| `5d72f9f` | build(compose): add staging and test overlays |
| `1244810` | chore(env): add production and staging env templates |
| `a97ad82` | build(make): add staging and test targets |
| `297a6e4` | build(compose): make env_file optional so config validates on a fresh checkout |
| `c6326a1` | docs(stage-02): add stage decisions draft |
| `6eab13a` | build(docker): start the server through octane:frankenphp (reverts the direct start of `177625b`, formats the Caddyfile, adds the `LOG_STDERR_FORMATTER` note) |
| next commit | docs(stage-02): record the commit hashes |

## Known limitations

- Production targets (`make production*`), Traefik overlays, `docker rollout`, drain hook and smoke test are Stage 07. The healthcheck already honours `/tmp/drain`; `stop_grace_period` and Caddy `grace_period` are set, but not yet exercised through a rollout. A `production` Compose project was only validated (`config -q`), never started.
- The whole env file goes into every application container (Compose `env_file`). Secrets in it are therefore visible to all PHP containers; the MySQL root password was removed from the env files entirely by review fix `63baa4c` (`MYSQL_RANDOM_ROOT_PASSWORD`).
- Env files must not contain `$` and `${...}` (Compose interpolates them); passwords with `$` need `$$`.
- `.env.staging` grants `documents_test` to the account named `documents` in `01-test-database.sql`; `run-tests.sh` repeats the grant for the configured `DB_USERNAME`.
- `docker compose exec app php ...` bypasses the entrypoint: php.ini falls back to the 11 MiB / 12 MiB defaults (equal to the default `UPLOAD_MAX_BYTES`), and `php -i` for other limits has to be run through `/usr/local/bin/docker-entrypoint`.
- Stage 03 should set `serve => false` on the skeleton `local` disk (`/storage/{path}` currently gives 403, not 404) and drop the unused skeleton tables; the `users`/`cache`/`jobs` migrations still run in `init`.
- The `rabbitmq` UI and Mailpit are published on `127.0.0.1` only in staging. Mailpit health uses `/mailpit readyz`.
- The health tests write three JSON error lines to stderr (logging of the simulated failures); they pass and do not affect the exit code.
- `make` runs in WSL or Linux. Stage 08 CI uses ubuntu runners (GNU make, bash, `docker compose` v2); the scripts use only bash and coreutils. Not yet run on a GitHub runner.
- E2E (`e2e` service, `test-e2e*` targets) belongs to Stage 06.

## Orchestrator review

Reviewed `a3c9c9c..b1a3f66`: `Dockerfile`, `docker-compose*.yml`, `docker/app/{Caddyfile,docker-entrypoint,php.ini}`, `Makefile`, `scripts/*.sh`, health endpoint.

Validation re-executed by the orchestrator (WSL Debian GNU Make 4.3 → Docker Desktop):

| Check | Result |
|---|---|
| `make ci` (pint, phpstan, unit, integration on MySQL `documents_test`) | PASS — 35 files style-clean, PHPStan no errors, Unit 1 passed, Feature+Integration 12 passed |
| `make staging-destroy && make staging` | exit 0; one image build (`documents-safe-app:staging Built`); `init` Exited (0); app, mysql, redis, rabbitmq, mailpit healthy |
| `GET /up`, `GET /health` | 200, `{"status":"ok","checks":{"database":"ok","redis":"ok","storage":"ok"}}` |
| `GET /` | 200, `Cache-Control: no-cache, private`, `Server: FrankenPHP Caddy`, `X-Content-Type-Options: nosniff` |
| `GET /build/assets/app-DgNAE5od.js` (gzip) | 200, `Cache-Control: public, max-age=31536000, immutable`, `Content-Encoding: gzip` |
| `/.env`, `/composer.json`, `/frankenphp-worker.php`, `/..%2f.env`, missing asset | 404 (missing asset not cached as immutable) |
| `/storage/x` | 403 from the skeleton `local` disk serve route → Stage 03 sets `serve => false` |
| 14 MB multipart body | 413 from Caddy; PHP limits 11534336 / 12582912 (derived from `UPLOAD_MAX_BYTES`) |
| processes | uid 1000: `php artisan octane:frankenphp`, `frankenphp run -c /etc/frankenphp/Caddyfile` |
| file in `documents-storage` after `--force-recreate app` | preserved |

Findings and corrections:
1. **Security — MySQL root password leaked into application containers** via the shared env file. Fixed in `63baa4c` (`fix(compose): stop passing the MySQL root password to application containers`): `MYSQL_RANDOM_ROOT_PASSWORD=yes`, variable removed from env templates and scripts. Re-verified: compose config valid (default, `internal-dbs`, staging+test), `make test-integration` 12 passed, `printenv | grep -c MYSQL_ROOT` in `app` = 0.
2. Commit `177625b` message mentions `frankenphp run`, superseded by `6eab13a` (history not rewritten; documented above).
3. Health-check failure tests print JSON error logs to the test output — cosmetic, accepted.
4. Carried forward to Stage 03: `serve => false` on the `local` disk; drop unused skeleton migrations (`users`, `cache`, `jobs`/`job_batches`; keep `failed_jobs`).

Stage 02 accepted.
