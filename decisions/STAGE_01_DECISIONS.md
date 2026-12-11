# Stage 01: Laravel foundation and tooling (draft)

## Implemented functionality

- Laravel 13 application skeleton (`laravel/laravel` v13.11.0, `laravel/framework` v13.46.0), created in a temporary directory inside a PHP 8.6 container and copied into the repository. `decisions/`, `.gitattributes` and the existing `.gitignore` were kept; `.gitignore` only got a few extra Laravel entries.
- `composer.json` pins `config.platform.php = 8.6.0` and requires `php ^8.6`. Runtime packages: `laravel/octane`, `vladimir-yuldashev/laravel-queue-rabbitmq`, `predis/predis`. Dev: `larastan/larastan`, `laravel/pint`, PHPUnit. `composer.lock` is committed. Scripts: `lint` (`pint --test`), `analyse` (`phpstan analyse --memory-limit=1G`), `test` (skeleton script: `config:clear` + `php artisan test`).
- `config/documents.php` with every setting from plan 3.8: `disk`, `upload_max_bytes`, `retention_seconds`, `per_page`, `cleanup_batch_size`, `outbox_batch_size`, `upload_rate_limit_per_minute`, `docx_max_entries`, `docx_max_uncompressed_bytes`, `testing_endpoints`, `notification_email`. New private `documents` disk in `config/filesystems.php` (local driver, root `storage/app/private`, `throw => true`).
- `config/queue.php`: `rabbitmq` connection (env `RABBITMQ_HOST/PORT/USER/PASSWORD/VHOST/QUEUE/HEARTBEAT`), `reroute_failed => true`, `failed_routing_key => '%s.failed'`; default connection `rabbitmq`; `failed_jobs` driver `database-uuids` (skeleton default, kept).
- Redis client `predis`; cache store and session driver default to `redis`; `app.timezone` = `APP_TIMEZONE` defaulting to `UTC`.
- Logging: default channel `stderr`, whose formatter defaults to `Monolog\Formatter\JsonFormatter` (override with `LOG_STDERR_FORMATTER`).
- Trusted proxies: `config('app.trusted_proxies')` parsed from `TRUSTED_PROXIES` (default `10.0.0.0/8,172.16.0.0/12,192.168.0.0/16`), applied in `bootstrap/app.php` via `$middleware->trustProxies()` with `X-Forwarded-For/Host/Port/Proto`.
- Octane: `config/octane.php` published, `server` defaults to `frankenphp` (`OCTANE_SERVER`), new `max_requests` key from `OCTANE_MAX_REQUESTS` (default 500; `octane:start` reads it as the default of `--max-requests`).
- Tooling: `pint.json` (laravel preset), `phpstan.neon` (larastan, level 6, no baseline), `phpunit.xml` with suites `Unit`, `Feature`, `Integration`. All `<env>` defaults use `force="false"` so real environment variables win; `APP_ENV=testing` is forced.
- Tests: `Feature/HealthCheckTest` (`/up`), `Feature/TrustedProxiesTest` (forwarded headers honoured for a trusted proxy, ignored for an untrusted client), `Integration/ConfigurationTest` (documents disk, documents settings, rabbitmq connection, runtime defaults). Neither needs MySQL, Redis or RabbitMQ.
- Frontend: `package.json` with exact devDependencies, `package-lock.json`, `.npmrc` (`registry=https://registry.npmjs.org/`, `ignore-scripts=true`, `audit=true`), `vite.config.js` (laravel plugin, inputs `resources/css/app.css` and `resources/js/app.js`, `refresh: true`), `resources/js/app.js` (Bootstrap JS, jQuery on `window.$`/`window.jQuery`), `resources/css/app.css` (imports Bootstrap CSS). No CDN. Tailwind and the font plugin were removed. The skeleton welcome page (72 KB of inline Tailwind CSS) was replaced with a tiny Bootstrap page that loads the Vite assets only when a build or hot file exists; Stage 05 replaces the UI.
- `/up` health route stays enabled. `.env.example` was updated to match the new defaults (Stage 02 rewrites it).

## Decisions and rationale

- **PHP 8.6 + predis.** phpredis does not compile on PHP 8.6, so `REDIS_CLIENT=predis` (predis 3.8.0). The `composer:2` image (PHP 8.6.0) lacks `mbstring`, `sockets` and `pcntl`, and the FrankenPHP image lacks `mbstring`, so none of them can be used as is. For this stage a throwaway tools image (`dunglas/frankenphp:1.14.1-php8.6-trixie` + `composer` + `install-php-extensions pdo_mysql pdo_sqlite pcntl sockets zip intl bcmath mbstring`) was built outside the repository. **Stage 02 must install `mbstring` too** (Laravel and php-amqplib require it; the plan lists only `pdo_mysql pcntl sockets zip intl bcmath`).
- **`php ^8.6` in `require`** together with the platform pin: the project targets exactly the container PHP, so Composer never resolves packages for older PHP.
- **Trusted proxies timing.** The `withMiddleware` callback runs when the HTTP kernel is resolved, before the config repository is loaded, so `config()` is unavailable there. The `trustProxies()` call is wrapped in `app()->booted(...)` to read the config after boot. The static state is read per request, so Octane workers behave correctly. Covered by `TrustedProxiesTest`.
- **RabbitMQ options.** In laravel-queue-rabbitmq 15 the heartbeat is `options.heartbeat` and the failed-message settings are `options.queue.*`. `failed_exchange` is omitted (empty values are ignored by the library; it falls back to `amq.direct`). `worker` stays `default`; Stage 04 sets the confirming queue class. `connection` stays `default` (the library's own factory), not an AMQP class name.
- **Logging default.** JSON as the `LOG_STDERR_FORMATTER` default is simple, so it is the actual default rather than a comment.
- **`APP_TIMEZONE`** is read from env with default `UTC` (plan 3.8 lists it); all stored timestamps are expected to be UTC.
- **Skeleton packages kept** (`laravel/tinker`, `pail`, `pao`, `collision`, `mockery`, `faker`) and the skeleton migrations (users, cache, jobs, failed_jobs): not clearly unused yet, and Stage 02/03 own the database layout. Removed: skeleton `AGENTS.md`, `CLAUDE.md`, `README.md` (boost guidelines pointing at host tooling), Tailwind, `@tailwindcss/vite`, `concurrently`, `@laravel/multiplex`, the `setup` composer script (it ran `npm install` and `migrate` on the host).
- **phpunit env.** `DB_CONNECTION=sqlite`/`:memory:` are defaults only, so Stage 02 can export MySQL variables for Feature/Integration runs. Same for cache, session, queue and mailer. Caveat: a container that exports `CACHE_STORE=redis` and similar also changes what unit tests use.
- **`.npmrc`** keeps skeleton `ignore-scripts=true` and `audit=true` and adds the explicit registry.

### Resolved versions

| Package | Version |
|---|---|
| php (platform) | 8.6.0 |
| laravel/framework | v13.46.0 |
| laravel/octane | v2.27.0 |
| vladimir-yuldashev/laravel-queue-rabbitmq | v15.0.2 |
| php-amqplib/php-amqplib | v3.8.0 |
| predis/predis | v3.8.0 |
| phpunit/phpunit | 12.5.48 |
| larastan/larastan | v3.16.0 |
| phpstan/phpstan | 2.4.0 |
| laravel/pint | v1.32.3 |
| vite | 8.4.2 |
| laravel-vite-plugin | 3.2.1 |
| bootstrap | 5.3.9 |
| @popperjs/core | 2.11.8 |
| jquery | 4.1.0 |
| @playwright/test | 1.66.0 |

## Modified components

New: `config/documents.php`, `config/octane.php`, `pint.json`, `phpstan.neon`, `tests/{Feature,Integration}/*`, `package-lock.json`, `composer.lock`.
Changed from the skeleton: `composer.json`, `config/{app,cache,database,filesystems,logging,queue,session}.php`, `bootstrap/app.php`, `phpunit.xml`, `.env.example`, `.gitignore`, `.npmrc`, `package.json`, `vite.config.js`, `resources/{css/app.css,js/app.js,views/welcome.blade.php}`.

## Validation

All PHP commands ran in a PHP 8.6.0 container with the repository mounted at `/app`; Node commands in `node:26.15.0-alpine` (Node 26.15.0, npm 11.21.3).

| # | Command | Result |
|---|---|---|
| 1 | `composer validate --strict` | `./composer.json is valid` |
| 2 | `composer install --no-interaction` from `composer.json` + `composer.lock` in a clean directory | OK, no platform requirements ignored; `composer check-platform-reqs` all `success`; `composer audit`: no advisories |
| 3 | `vendor/bin/pint --test` | PASS, 31 files |
| 4 | `vendor/bin/phpstan analyse --memory-limit=1G` | `[OK] No errors` (level 6) |
| 5 | `php artisan test` | 9 passed (39 assertions), SQLite in-memory |
| 6 | `npm ci && npm run build` | OK; `public/build/manifest.json`, `assets/app-BbRluUcX.css`, `assets/app-DgNAE5od.js` (build output is gitignored) |
| 7 | `grep -rn "env(" app routes bootstrap database` | no matches (exit 1) |
| 8 | registry hosts in `package-lock.json` | 51 `resolved` URLs, all `https://registry.npmjs.org` |

## Commits

| Hash | Subject |
|---|---|
| `1a6c1f9` | build: scaffold Laravel 13 application |
| `2385f24` | build(deps): add octane, rabbitmq queue driver, predis and larastan |
| `694e45c` | chore(tooling): configure pint, larastan and phpunit suites |
| `427c13c` | feat(config): add documents, queue, redis, logging and proxy configuration |
| `c460b63` | feat(config): publish octane config with frankenphp default and max requests |
| `f6d9147` | build(frontend): set up vite with bootstrap, jquery and playwright |
| next commit | docs(stage-01): add stage decisions draft (this file; its hash is in `git log`) |

## Known limitations

- `redis`, `rabbitmq` and MySQL were not contacted: no service ran in this stage. Defaults for cache, session and queue only take effect when those services exist (Stage 02). The test suite overrides them with array/sync drivers.
- `.env.example` is an interim version; Stage 02 owns the final `.env.example` and `.env.staging`.
- Skeleton migrations still create `users`, `password_reset_tokens`, `sessions`, `cache`, `jobs`, `job_batches` tables; Stage 02/03 decide what stays. `failed_jobs` is needed.
- `OCTANE_WORKERS` is not part of `config/octane.php`; Stage 02 passes it as `octane:start --workers`.
- The tools image used here is not committed; the project Dockerfile comes in Stage 02.

## Orchestrator review

Reviewed commits `1a6c1f9..cb77467` (diff, `bootstrap/app.php`, `config/queue.php`, `config/documents.php`, `phpunit.xml`, lockfiles).

Validation re-executed by the orchestrator (2026-12-11, `ds-tools:stage01` = FrankenPHP 1.14.1 / PHP 8.6.0 + extensions; `node:26.15.0-alpine`):

| Check | Result |
|---|---|
| `composer validate --strict` | valid |
| `vendor/bin/pint --test` | PASS, 31 files |
| `vendor/bin/phpstan analyse` | No errors |
| `php artisan test` | 9 passed (39 assertions) |
| `npm ci && npm run build` | `manifest.json`, `app-BbRluUcX.css`, `app-DgNAE5od.js` |
| `grep -rn "env(" app routes bootstrap database` | no matches |
| `package-lock.json` resolved hosts | 51 × registry.npmjs.org only |

Findings:
- Trusted proxies applied in `app()->booted()` — verified that `Middleware::trustProxies()` sets static state on `TrustProxies`, so late application is effective for every request (also under Octane, where the app boots once per worker). Accepted.
- **Carried forward to Stage 02:** `mbstring` must be added to the extension list (absent in the FrankenPHP 8.6 image).
- **Carried forward to Stage 03:** skeleton migrations `create_users_table` (users, password reset tokens, sessions) and `create_cache_table` are unused (no authentication, sessions/cache on Redis) and should be removed; keep `failed_jobs` (from `create_jobs_table`; `jobs`/`job_batches` may be dropped as the queue is RabbitMQ).
- **Carried forward to Stage 04:** php-amqplib needs `read_write_timeout` ≥ 2 × heartbeat; set it explicitly in the `rabbitmq` connection options. `notification_email` has no default — validate it at notification time and fail loudly.

No correction round was required. Stage 01 accepted.
