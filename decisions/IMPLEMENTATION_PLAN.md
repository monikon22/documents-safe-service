# Implementation Plan — Documents Safe

Source of requirements: [`MAIN_PROMPT.md`](MAIN_PROMPT.md).
This file is the single source of truth for stage boundaries and **cross-stage contracts** (section 3).
Every implementation agent must read sections 1–4 before touching code; contracts may only be changed by the orchestrator.

## 0. Progress

| Stage | Title | Depends on | Status | Decisions |
|---|---|---|---|---|
| 01 | Laravel foundation & tooling | — | done | [STAGE_01](STAGE_01_DECISIONS.md) |
| 02 | Runtime infrastructure (Docker, FrankenPHP/Caddy, staging, Makefile core) | 01 | done | [STAGE_02](STAGE_02_DECISIONS.md) |
| 03 | Domain core: upload, listing, deletion, expiration, outbox | 02 | done | [STAGE_03](STAGE_03_DECISIONS.md) |
| 03b | Test performance: no bind mounts, layer order, build once, parallel tests (contract 3.12) | 03 | done | [STAGE_03B](STAGE_03B_DECISIONS.md) |
| 04 | Messaging: outbox relay, RabbitMQ, consumer, mail | 03 | done (merged) | [STAGE_04](STAGE_04_DECISIONS.md) |
| 05 | Frontend UI (Blade + Bootstrap + jQuery) | 02 + contracts 3.6/3.7 (merge after 03) | done (merged) | [STAGE_05](STAGE_05_DECISIONS.md) |
| 06a | Affected E2E spec selection (script, map, self-tests) | contract 3.11 | done (merged) | [STAGE_06A](STAGE_06A_DECISIONS.md) |
| 07 | Production deployment: Traefik, rollout, rollback, smoke test | 03, 05 (phase 2 after 03b) | done (merged) | [STAGE_07](STAGE_07_DECISIONS.md) |
| 09 | Documentation (README.md / README.ru.md) — draft | 03, 05 | done (merged) | [STAGE_09](STAGE_09_DECISIONS.md) |
| 06s | E2E scaffold: Playwright config, runner image, support helpers, make targets, CI job (passes with no specs) | 04, 05, 06a | done | [STAGE_06S](STAGE_06S_DECISIONS.md) |
| 08a | GHCR retention workflow | — | done (merged) | [STAGE_08A](STAGE_08A_DECISIONS.md) |
| 08 | GitHub Actions: CI, nightly, GHCR publish | 06s, 07, 08a | done (green on GitHub, run 48840754920) | [STAGE_08](STAGE_08_DECISIONS.md) |
| 08b | CI skip for documentation: `[skip ci]` convention (GitHub native) documented in AGENTS.md and README, `paths-ignore` for docs-only changes (`README*.md`, `decisions/**`, `docs/**`) on push/pull_request, note about required status checks | 08 (after the first GitHub run) | done | [STAGE_08B](STAGE_08B_DECISIONS.md) |
| 09f | Documentation final sync (first release, without E2E specs) | 08, 08b | in progress | — |
| fr | Final review fixes (audit): image name in .env.example, runtime npm deps + audit, SESSION_SECURE_COOKIE, CSP + delete throttle, octane stub, documented limitations | 09f | in progress | — |
| 06 | Playwright E2E specs (owner: last stage, after the first release). Checklist: remove `--pass-with-no-tests` from `scripts/run-e2e.sh`; give `only_changed` a real Git context or drop it from the selector output; rate-limit headroom for parallel uploads | 06s, 09f, fr | pending | — |
| — | Final review (`FINAL_REVIEW.md`) | all | pending | — |

**Requirement changes**
- 2026-12-11 — Owner: documentation-only changes must not run the CI pipeline (`[skip ci]` support). Implemented as stage 08b after the first GitHub run.
- 2026-12-11 — Owner: ship the first release without E2E specs. CI and the E2E scaffold (config, runner image, helpers, make targets, CI job) come now; the Playwright specs are the last stage.
- 2026-12-11 — Nginx removed from the stack by the project owner (MAIN_PROMPT updated). FrankenPHP/Caddy serves both PHP and static assets; Traefik routes directly to `app`; only one custom image (`-app`) is built and published.

**Parallelism** (owner request 2026-12-11: run independent stages concurrently). Work that relies only on fixed contracts runs in isolated git worktrees and is merged into `main` by the orchestrator after review: 05 ∥ 03, 06a ∥ 03, 08a ∥ 03; 03b ∥ 04 (04 isolated via `STAGING_PROJECT=documents-safe-s04`, `IMAGE_TAG=s04`, `TEST_IMAGE`, own ports); 07 and 09-draft moved before E2E/CI on owner request (2026-12-11) because E2E and CI validation take long: 07 phase 1 (authoring + static validation) ∥ 03b/04, 07 phase 2 (rollout smoke test under traffic) once 03b frees Docker; 09 drafted from implemented stages, final sync (09f) after 08.
At most two Compose stacks at a time, each in its own Compose project with its own host ports and image tags (8 GB RAM). Worktree agents never bind-mount for repeated checks (3.12).

## 1. Environment facts (verified 2026-12-11)

- Host: Windows 11, Docker Desktop 29.4.3 (Compose v5.1.4, Buildx 0.33). Host PHP is 8.2 (too old) — **every composer / artisan / npm / phpunit command runs inside containers**.
- GNU Make 4.3 and Bash are available in WSL: `wsl -d Debian -- bash -lc 'cd "/mnt/d/Projects/Intellij Idea/documents-safe-service" && make help'`. The repository path contains a space; Makefile and scripts must quote paths.
- `core.autocrlf=true` globally; `.gitattributes` forces LF. `core.filemode=false`: mark scripts executable with `git update-index --chmod=+x <file>` **and** invoke them as `bash scripts/x.sh` from Make/CI.
- A local `commit-msg` hook rejects non-Conventional-Commit subjects and any attribution trailers (`Co-Authored-By`, `Claude-Session`, …). Never add such trailers; never use `--no-verify`.
- `docker rollout` plugin is not installed on the host (installation is part of stage 07).

## 2. Selected versions

| Component | Version | Notes |
|---|---|---|
| PHP | 8.6.0 (ZTS, from FrankenPHP image) | latest stable 8.x. Composer `config.platform.php = 8.6.0` |
| FrankenPHP image | `dunglas/frankenphp:1.14.1-php8.6-trixie` | Caddy 2.11.9 |
| Laravel | framework ^13.46 (skeleton v13.11.0) | requires PHP ^8.3 |
| laravel/octane | ^2.27 | server = frankenphp |
| vladimir-yuldashev/laravel-queue-rabbitmq | ^15.0.2 | php-amqplib ^3.8; publisher confirms added via custom queue class |
| predis/predis | latest ^3 | **phpredis does not compile on PHP 8.6** (`redis_cluster.c` build error, verified) → `REDIS_CLIENT=predis` |
| PHPUnit | ^12.5 or ^13 (whatever Laravel 13 skeleton resolves) | test runner `php artisan test` |
| larastan/larastan | ^3.16 | PHPStan level 6 minimum |
| laravel/pint | ^1.32 | |
| Node (build only) | `node:26.15.0-alpine` | Node 26 = active LTS |
| Vite / laravel-vite-plugin | 8.4.x / 3.2.x | |
| Bootstrap / @popperjs/core | 5.3.9 / 2.11.8 | |
| jQuery | 4.1.0 | |
| @playwright/test | 1.66.0 | image `mcr.microsoft.com/playwright:v1.66.0-noble` (must match) |
| MySQL | `mysql:9.7.4` | 9.7 = current LTS line |
| Redis | `redis:8.12.2-alpine` | AOF enabled |
| RabbitMQ | `rabbitmq:4.4.1-management-alpine` | |
| Mailpit | `axllent/mailpit:v1.35.0` | |
| Traefik (tests only) | `traefik:v3.8.2` | production uses an existing external Traefik |
| docker-rollout | v0.14 | pinned |

Pin all image tags exactly as above. Any deviation must be justified in the stage decisions file.

## 3. Cross-stage contracts

### 3.1 Repository layout (target)

```
app/Http/Controllers/{DocumentController.php, DocumentPageController.php, HealthController.php, Testing/...}
app/Http/Requests/StoreDocumentRequest.php
app/Http/Resources/DocumentResource.php
app/Models/{Document.php, DocumentDeletionEvent.php, NotificationDelivery.php}
app/Enums/DeletionReason.php                     # manual | expired
app/Services/Documents/{DocumentUploadService, DocumentDeletionService, DocumentCleanupService, ...}
app/Services/Documents/Validation/{PdfInspector, DocxInspector, ...}
app/Services/Outbox/OutboxRelay.php
app/Queue/ConfirmingRabbitMQQueue.php            # publisher confirms
app/Jobs/SendDocumentDeletedNotification.php
app/Mail/DocumentDeletedMail.php
app/Console/Commands/{CleanupDocuments, RelayOutbox}.php
config/documents.php, config/queue.php (rabbitmq connection), config/octane.php
database/migrations, database/seeders/{DatabaseSeeder, StagingSeeder}.php
resources/views/{layouts/app, documents/upload, documents/index, mail/document-deleted}.blade.php
resources/js/{app.js, upload.js, documents.js}, resources/css/app.css
tests/{Unit, Feature, Integration}, tests/Fixtures/files/*, tests/e2e/**
docker/{app, mysql}/... (incl. docker/app/Caddyfile), Dockerfile, docker-compose*.yml, Makefile, scripts/*.sh
```

### 3.2 Database schema (MySQL 9.7, utf8mb4 / utf8mb4_0900_ai_ci, all timestamps UTC)

`documents`
| column | type | notes |
|---|---|---|
| id | char(26) PK | ULID (`HasUlids`) |
| original_name | varchar(255) | sanitized display name (no path components, control chars stripped) |
| storage_path | varchar(255) unique | relative to disk, e.g. `documents/2026/12/<ulid>.pdf` |
| extension | varchar(8) | `pdf` or `docx`, derived from detected type |
| mime_type | varchar(127) | detected server-side |
| size_bytes | unsigned bigint | |
| uploaded_at | timestamp(6) | |
| expires_at | timestamp(6) | `uploaded_at + FILE_RETENTION_SECONDS` |
| deleted_at | timestamp(6) null | logical deletion claim (single winner) |
| deletion_reason | varchar(16) null | `manual` / `expired` |
| purged_at | timestamp(6) null | physical file removed (or confirmed missing) |
| created_at / updated_at | timestamp | |

Indexes: `(deleted_at, expires_at)`, `(deleted_at, purged_at)`, `(uploaded_at)` for listing order.

`document_deletion_events` (transactional outbox)
| column | type | notes |
|---|---|---|
| id | char(26) PK | ULID = **event_id** |
| document_id | char(26) **unique** | one logical deletion event per document (duplicate prevention) |
| payload | json | event payload v1 (3.3) |
| attempts | unsigned int default 0 | publish attempts |
| next_attempt_at | timestamp(6) null | backoff gate |
| last_error | text null | truncated |
| published_at | timestamp(6) null | broker confirmed |
| created_at / updated_at | | |

Index: `(published_at, next_attempt_at)`.

`notification_deliveries` (consumer idempotency): `event_id` char(26) PK, `delivered_at` timestamp(6), `created_at`.

Plus Laravel defaults: `cache`/`jobs` tables not required (cache/session/locks on Redis); keep `failed_jobs` (database-uuids) for permanently failed notification jobs.

### 3.3 Deletion event payload v1

```json
{
  "schema": "document.deleted.v1",
  "event_id": "01J…",
  "document_id": "01J…",
  "original_name": "report.pdf",
  "extension": "pdf",
  "size_bytes": 12345,
  "reason": "manual",
  "uploaded_at": "2026-12-11T10:00:00.000000Z",
  "deleted_at": "2026-12-11T11:00:00.000000Z"
}
```

### 3.4 Lifecycle semantics

- **Upload**: validate (extension whitelist + finfo MIME + content inspection) → store under generated `<ulid>.<ext>` on the private disk → insert row. If the insert fails, delete the stored file. Original filename is metadata only.
- **Availability**: a document is *active* iff `deleted_at IS NULL AND expires_at > now()`. Every read/delete path uses this scope, so expired files disappear immediately even before cleanup runs.
- **Deletion (shared service, manual and expired)**:
  1. DB transaction: conditional claim `UPDATE documents SET deleted_at=?, deletion_reason=? WHERE id=? AND deleted_at IS NULL` (+ `expires_at > now` for manual, `expires_at <= now` for expired). Affected rows = 0 → not found / already deleted (idempotent, no event). Insert the outbox row in the same transaction (unique `document_id` is a second guard).
  2. After commit: delete the physical file (missing file = success), set `purged_at`. Failure is logged and left for reconciliation.
- **Cleanup command** `documents:cleanup {--batch=}` (scheduler, every minute, `withoutOverlapping()` + `onOneServer()` on Redis locks): claims expired active documents in bounded batches via the deletion service (reason `expired`), then reconciles rows with `deleted_at IS NOT NULL AND purged_at IS NULL` (retry physical delete).
- **Outbox relay** `outbox:relay {--batch=}` (scheduler, every 10 seconds, `withoutOverlapping()`): selects unpublished due rows `FOR UPDATE SKIP LOCKED`, pushes `SendDocumentDeletedNotification` to RabbitMQ with publisher confirms, sets `published_at`; on failure increments `attempts`, sets `next_attempt_at` with capped exponential backoff, stores `last_error`. Never gives up silently (attempts are unbounded for publishing; failures are logged at `error`).
- **Delivery guarantee**: at-least-once from outbox to consumer. Consumer dedupes by `event_id` in `notification_deliveries`; a crash between mail send and the dedupe insert can produce a duplicate email (documented).
- The HTTP request never talks to RabbitMQ or SMTP.

### 3.5 RabbitMQ contract

- Laravel queue connection `rabbitmq` (driver from laravel-queue-rabbitmq), `worker` option = `App\Queue\ConfirmingRabbitMQQueue` (enables `confirm_select`, waits for ack with `RABBITMQ_CONFIRM_TIMEOUT`, throws on nack/timeout).
- Queue `notifications` (durable, `quorum` optional — decide in stage 04 and document), persistent messages, `reroute_failed=true` → dead-letter queue `notifications.failed` (declared durable).
- Job `SendDocumentDeletedNotification`: `$tries = 5`, `backoff = [10, 30, 60, 120]` seconds, `failed()` logs structured error. Retries use the library's delayed re-publish (TTL + DLX).
- Consumer command (queue-worker service): `php artisan rabbitmq:consume rabbitmq --queue=notifications --tries=5 --timeout=60 --max-time=3600 --sleep=1` (exact flags may be adjusted in stage 04). SIGTERM → finish current job, exit 0.
- Default queue connection for the app: `rabbitmq`. Cache, sessions, locks, rate limiter: Redis.

### 3.6 HTTP contract

| Method | Path | Name | Response |
|---|---|---|---|
| GET | `/` | `documents.upload` | HTML upload page |
| GET | `/documents` | `documents.index` | HTML management page (data loaded by AJAX) |
| GET | `/api/documents?page=N` | `api.documents.index` | JSON paginated list of active documents |
| POST | `/api/documents` | `api.documents.store` | 201 JSON `{data: Document}`; 422 Laravel validation JSON; 429 throttled |
| DELETE | `/api/documents/{id}` | `api.documents.destroy` | 204; 404 if not active |
| GET | `/up` | — | Laravel liveness (no dependencies) |
| GET | `/health` | `health` | readiness JSON `{status, checks:{database, redis, storage}}`, 200 / 503. **Does not check RabbitMQ.** |
| POST | `/_testing/documents/{id}/expire` | — | staging/testing only: set `expires_at` to the past |
| POST | `/_testing/cleanup` | — | staging/testing only: run `documents:cleanup` synchronously |

All JSON routes are in `routes/web.php` under prefix `api` with the `web` middleware (session + CSRF; jQuery sends `X-CSRF-TOKEN` from `<meta name="csrf-token">`). Upload route throttled by named limiter `uploads` (`UPLOAD_RATE_LIMIT_PER_MINUTE`, per IP).
`/_testing/*` routes are registered **only** when `config('documents.testing_endpoints')` is true **and** the environment is not `production` (`TESTING_ENDPOINTS_ENABLED=true` only in `.env.staging`).

Document JSON resource:
```json
{"id":"01J…","original_name":"a.pdf","extension":"pdf","mime_type":"application/pdf","size_bytes":1234,
 "size_human":"1.2 KB","uploaded_at":"…Z","expires_at":"…Z","expires_in_seconds":86000}
```
List response: `{data:[…], meta:{current_page,last_page,per_page,total}}`, ordered by `uploaded_at desc, id desc`, `per_page = DOCUMENTS_PER_PAGE` (default 10).

### 3.7 UI selectors (`data-testid`)

Layout: `nav-upload`, `nav-documents`.
Upload page: `upload-form`, `upload-input`, `upload-submit`, `upload-progress` (Bootstrap progress bar, `aria-valuenow` 0–100), `upload-success`, `upload-error`.
Management page: `documents-loading`, `documents-empty`, `documents-error`, `documents-retry`, `documents-table`, `document-row` (attr `data-document-id`), `document-name`, `document-type`, `document-size`, `document-uploaded-at`, `document-expires-at`, `document-remaining`, `document-delete`, `documents-pagination`, `page-link` (attr `data-page`), `documents-alert` (attr `data-state=success|error`).
Delete confirmation: Bootstrap modal `delete-modal`, `delete-confirm`, `delete-cancel`. **Never use `window.confirm`/`alert`.**

### 3.8 Configuration (environment variable names)

App: `APP_NAME, APP_ENV, APP_KEY, APP_DEBUG, APP_URL, APP_TIMEZONE=UTC, LOG_CHANNEL=stderr, LOG_LEVEL, LOG_STDERR_FORMATTER` (JSON logs).
Documents: `DOCUMENTS_DISK=documents` (local driver, root `storage/app/private`), `UPLOAD_MAX_BYTES=10485760`, `FILE_RETENTION_SECONDS=86400`, `DOCUMENTS_PER_PAGE=10`, `CLEANUP_BATCH_SIZE=100`, `CLEANUP_TIME_BUDGET_SECONDS=45`, `OUTBOX_BATCH_SIZE=100`, `UPLOAD_RATE_LIMIT_PER_MINUTE=30`, `DOCX_MAX_ENTRIES=1000`, `DOCX_MAX_UNCOMPRESSED_BYTES=104857600`, `TESTING_ENDPOINTS_ENABLED=false`.
Notifications: `NOTIFICATION_EMAIL`, `MAIL_MAILER, MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_SCHEME, MAIL_FROM_ADDRESS, MAIL_FROM_NAME`.
RabbitMQ: `QUEUE_CONNECTION=rabbitmq, RABBITMQ_HOST, RABBITMQ_PORT=5672, RABBITMQ_USER, RABBITMQ_PASSWORD, RABBITMQ_VHOST=/, RABBITMQ_QUEUE=notifications, RABBITMQ_HEARTBEAT=30, RABBITMQ_CONFIRM_TIMEOUT=5`.
DB / Redis: `DB_CONNECTION=mysql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD`, `REDIS_CLIENT=predis, REDIS_HOST, REDIS_PORT, REDIS_PASSWORD, CACHE_STORE=redis, SESSION_DRIVER=redis`.
Octane: `OCTANE_SERVER=frankenphp, OCTANE_WORKERS, OCTANE_MAX_REQUESTS=500, OCTANE_HTTPS=false`.
Proxy: `TRUSTED_PROXIES` (CIDR list of the Traefik network; default private ranges — the app port is never published in production, so only Traefik/the Docker network can reach it).
Images / compose: `APP_IMAGE, IMAGE_TAG, COMPOSE_PROJECT_NAME, COMPOSE_PROFILES`. Assets: `ASSET_RETAIN_RELEASES=5`.
Staging host ports (bound to `127.0.0.1`): `STAGING_HTTP_PORT=8080`, `MAILPIT_UI_PORT=8025`, `RABBITMQ_UI_PORT=15672`.
Traefik: `TRAEFIK_ENABLED, TRAEFIK_ROUTER_NAME, TRAEFIK_DOMAIN, TRAEFIK_NETWORK, TRAEFIK_ENTRYPOINTS, TRAEFIK_TLS_ENABLED, TRAEFIK_CERT_RESOLVER`.

`env()` is called **only** in `config/*.php`.
Upload limit single source of truth: `UPLOAD_MAX_BYTES`. Laravel rule `max:` = bytes/1024; PHP `upload_max_filesize`/`post_max_size` and the Caddy `request_body max_size` are derived from it at container start (entrypoint exports env vars consumed by php.ini `${VAR}` syntax and the Caddyfile `{$VAR}` placeholders) with +2 MiB multipart headroom.

### 3.9 Docker contract

- **No Nginx.** FrankenPHP (Caddy) is the only HTTP server: it serves `public/` static files directly and passes everything else to the Octane worker. Traefik (production) routes straight to `app`.
- One `Dockerfile`, targets: `base` (FrankenPHP + extensions), `vendor` (composer `--no-dev`), `assets` (node build), `app` (production runtime incl. compiled `public/build`), `dev` (app + dev dependencies + source baked in, used for lint/analyse/tests).
- Image: `${APP_IMAGE}:${IMAGE_TAG}` (only custom image); OCI labels `org.opencontainers.image.revision` / `.version` used to verify that a pulled tag is the requested release.
- App listens on **8000** (Octane FrankenPHP, plain HTTP — TLS terminates at Traefik), non-root user, custom Caddyfile `docker/app/Caddyfile` passed to Octane (verify the exact Octane option, e.g. `octane:frankenphp --caddyfile=`) that: serves `/build/*` with `Cache-Control: public, max-age=31536000, immutable`; sets `no-cache` semantics for HTML/JSON (Laravel responses); limits `request_body max_size`; enables `encode zstd gzip`; denies dotfiles and anything outside `public/`; sets basic security headers; keeps access logs JSON on stdout.
- Health: liveness `GET /up`, readiness `GET /health`; container healthcheck = `test ! -f /tmp/drain && curl -fsS http://127.0.0.1:8000/health`. Traefik ignores containers that are not healthy, which is how draining works during rollout.
- Services: `app`, `scheduler` (`php artisan schedule:work`), `queue-worker` (consumer), `rabbitmq`; profile `internal-dbs`: `mysql`, `redis`; staging override adds `mailpit`, `init` (one-shot: wait for DB, `migrate --force`, `db:seed --class=StagingSeeder --force`), host ports (`127.0.0.1:${STAGING_HTTP_PORT}:8000` for app). `app`/`scheduler`/`queue-worker`/`init` share the image; only `app` declares `build:`. Production `app` has no `ports` and no `container_name` (required by docker-rollout).
- Named volumes: `documents-storage` (→ `/app/storage/app/private`, mounted in app/scheduler/queue-worker), `static-assets` (shared hashed assets, app only, see below), `mysql-data`, `redis-data`, `rabbitmq-data`.
- **Asset transition** (old and new `app` coexist during rollout and Traefik may send an asset request to either): the image keeps its compiled assets outside the web root (e.g. `/app/build-assets/`), `public/build/manifest.json` stays baked in the image (so each container renders tags for its own build), and `public/build/assets` is the shared `static-assets` volume. The app entrypoint, before starting Octane, copies its assets into the volume without overwriting (`cp -n`), records its manifest under `public/build/assets/.manifests/<revision>.json`, and prunes asset files not referenced by the most recent `ASSET_RETAIN_RELEASES` (default 5) recorded manifests. Hash-named files are immutable, so concurrent copies are safe.
- Compose project names: production `documents-safe`, staging `documents-safe-staging`.
- Test runner overlay `docker-compose.test.yml` (on top of staging): service `tests` (target `dev`, no bind mount, DB `documents_test` created by MySQL init script, never touches staging data) and service `e2e` (Playwright image).

### 3.10 Makefile targets (owner stage)

Stage 02: `help, staging, staging-build, staging-deploy, staging-stop, staging-logs, staging-status, staging-migrate, staging-seed, test, test-unit, test-integration, lint, analyse, ci`.
Stage 06: `test-e2e, test-e2e-affected` (+ include E2E in `test`/`ci`).
Stage 07: `production, production-deploy, production-rollback, production-pull, production-stop, production-logs, production-status, production-migrate`, plus `install-rollout`, `smoke-rollout`.
Complex logic lives in `scripts/*.sh` (`set -Eeuo pipefail`, explicit exit codes, non-interactive, no secret echo).

### 3.11 E2E spec files (Stage 06 writes them, Stage 06a maps to them)

All under `tests/e2e/specs/`, helpers under `tests/e2e/support/`, config `playwright.config.ts` at the repo root.

| Spec | Covers |
|---|---|
| `navigation.spec.ts` | navbar links, page titles, 404 page |
| `upload.spec.ts` | async PDF and DOCX upload, progress bar, success state, file appears in management page, persistence after reload |
| `upload-validation.spec.ts` | invalid types, disguised/corrupted files, oversized files, server validation errors, rate-limit error rendering |
| `documents-list.spec.ts` | loading/empty/error/retry states, table contents, human sizes, dates and remaining time, pagination |
| `documents-delete.spec.ts` | confirmation modal, cancellation, successful deletion, deleting an already-removed document |
| `expiration.spec.ts` | logical expiry hides a document immediately, scheduled/forced cleanup, expired notification |
| `notifications.spec.ts` | manual and expired deletion emails in Mailpit (recipient, subject, file name, reason) through the real RabbitMQ consumer |
| `responsive.spec.ts` | mobile/tablet layouts of both pages |

Path → spec mapping lives in `tests/e2e/affected-map.json`; the selector is `scripts/e2e-affected.mjs`.

### 3.12 Test execution performance (owner requirement 2026-12-11)

- **No bind mounts** for tests, lint, static analysis or E2E — locally or in CI. Bind mounts from the Windows/WSL filesystem (`/mnt/d`, `D:/...`) make PHP autoloading and Node module resolution orders of magnitude slower. Sources are baked into images through the BuildKit context; `.dockerignore` keeps the context small.
- **Layer order**: dependency layers depend only on lockfiles. The `dev` image is `base` + a `vendor-dev` stage (`composer install` with dev deps from `composer.json`/`composer.lock` only) + source `COPY` + `dump-autoload`. A code-only change must rebuild only the final COPY/autoload layers (target: warm rebuild in seconds, never a fresh `composer install`). Same for the Playwright image (`npm ci` layer keyed on `package-lock.json`).
- **Build once per invocation**: `make ci` / `make test` build the test image once and reuse it for lint, analyse, unit and integration runs.
- **Parallelism**: `brianium/paratest` as a dev dependency; Unit, Feature and Integration suites run with `php artisan test --parallel` (process count configurable, default = CPU count) unless measurements show a suite is faster serially — then document why. MySQL parallel testing uses per-process databases `documents_test_test_N`: the app account gets privileges on `documents\_test%` via `docker/mysql/init`. Tests must be isolation-safe under parallel execution (no shared files/queues/keys without per-process suffixes — `ParallelTesting::token()`). PHPStan uses its parallel mode; Pint uses `--parallel` if the installed version supports it. Playwright uses multiple workers with per-test data isolation.
- Worktree agents must not bind-mount their worktree into PHP containers for repeated runs; they build a uniquely tagged `dev` image from their worktree (`docker build --target dev -t documents-safe-dev:<branch> .`) and run checks in it.
- Timings (cold and warm) of `make lint`, `make analyse`, `make test-unit`, `make test-integration`, `make ci` are recorded in the stage decisions.

## 4. Rules for every implementation agent

1. Read `decisions/MAIN_PROMPT.md`, this plan and previous `STAGE_##_DECISIONS.md` files first.
2. Follow the karpathy guidelines: minimum code that satisfies the requirement, no speculative abstractions, no placeholders/TODOs for required behaviour.
3. Run PHP/Node tooling only in containers (see section 1). Never claim a check passed without running it; paste the exact commands and results into the stage decisions draft.
4. Commit with Conventional Commits, atomic and self-contained, **no attribution trailers**. Do not commit `.env`, `vendor/`, `node_modules/`, build output, logs, credentials or temp files. Never rewrite history, never push.
5. Use Serena for navigating/editing existing PHP code where practical; direct file tools are approved for creating files and for non-PHP files.
6. Write a draft `decisions/STAGE_##_DECISIONS.md` (sections: Implemented functionality; Decisions & rationale; Modified components; Validation (commands + results); Commits; Known limitations). The orchestrator adds review findings.
7. Do not modify files owned by another in-flight stage (section 5).

## 5. Stage details

### Stage 01 — Laravel foundation & tooling
Deliverables: Laravel 13 skeleton (created in a temp dir via `composer create-project`, then moved in — repo is not empty), `composer.json` with `config.platform.php=8.6.0`, octane, laravel-queue-rabbitmq, predis; dev: larastan, pint, phpunit; `composer.lock`. `phpstan.neon` (larastan, level ≥ 6, `app/`, `config/`, `database/`, `routes/`), `pint.json` (laravel preset). PHPUnit suites `Unit`, `Feature`, `Integration`. `config/documents.php` with all documents settings from 3.8. Queue connection `rabbitmq` skeleton in `config/queue.php` (no custom class yet). Redis client predis, cache/session redis, log channel stderr with JSON formatter option, `APP_TIMEZONE`/`timezone=UTC`. Trusted proxies wired from `config` (bootstrap/app.php). Frontend: `package.json` + `package-lock.json` (registry.npmjs.org, `.npmrc` pinned), Vite 8 + laravel-vite-plugin, Bootstrap 5.3.9 + Popper, jQuery 4.1.0, `resources/js/app.js` importing them, `@playwright/test` as devDependency. Remove unused skeleton parts (Tailwind if present, welcome view may stay until stage 05).
Acceptance: `composer validate --strict`, `composer install`, `pint --test`, `phpstan analyse`, `php artisan test` (skeleton) pass in `composer:2`-style PHP 8.6 container; `npm ci && npm run build` pass in `node:26.15.0-alpine` and emit hashed files + `manifest.json`; lockfiles committed; no `env()` outside `config/`.

### Stage 02 — Runtime infrastructure
Deliverables: `Dockerfile` (all targets in 3.9, BuildKit cache mounts, non-root, exec-form, `STOPSIGNAL`, no secrets), `.dockerignore`, `docker/app/*` (php.ini production, `Caddyfile` per 3.9 — static files, `/build/` immutable caching, HTML/JSON not immutable, compression, request body limit, timeouts, security headers, deny dotfiles/sensitive paths —, entrypoint deriving upload limits and syncing shared assets per 3.9, Octane start command with workers/max-requests, Caddy data/config dirs writable by the non-root user), `docker/mysql/init/*.sql` (test DB `documents_test` + grants, staging only), `docker-compose.yml`, `docker-compose.staging.yml`, `docker-compose.test.yml`, `.env.example`, `.env.staging` (non-production credentials; APP_KEY handling: `scripts/ensure-app-key.sh` generates once into the env file without printing it), `Makefile` (stage-02 targets), `scripts/` helpers, `/health` endpoint (`HealthController`), Octane config (`max_requests`, workers, no request state in singletons), StagingSeeder stub that is a no-op until stage 03 adds fixtures.
Acceptance: `docker compose config` valid **with and without** `internal-dbs`; `make staging` (via WSL) from a clean state builds the app image once (verify build log), runs init once, all services healthy; `curl` against the published staging port (FrankenPHP directly): `/up` 200, `/health` 200 JSON, `/build/assets/*.js` has `Cache-Control: public, max-age=31536000, immutable` and is compressed when requested, `/` HTML without immutable, `/.env`, `/../composer.json`-style and non-public paths are not served; app served by FrankenPHP/Octane (process check + response headers); upload limit derivation verified (`php -i` inside container and an over-limit request rejected by Caddy/PHP with a clean error); assets of a previous build remain served after rebuilding with a changed asset (shared volume); files in `documents-storage` survive `docker compose up -d --force-recreate`; `make lint`, `make analyse`, `make test-unit`, `make test-integration` run in containers.

### Stage 03 — Domain core
Deliverables: migrations (3.2), models + enum, `StoreDocumentRequest`, inspectors (PDF magic/EOF + finfo; DOCX via `ZipArchive`: required parts, entry count/uncompressed size/compression ratio limits, no `vbaProject.bin`, no encrypted or path-traversal entries), upload/deletion/cleanup services, `DocumentResource`, controllers (thin), routes (3.6), rate limiter, `documents:cleanup` + schedule, `/_testing/*` routes, staging seeder with deterministic fixtures (`tests/Fixtures/files/sample.pdf`, `sample.docx`, plus invalid fixtures: disguised exe-as-pdf, corrupted docx, macro docx, zip bomb-ish docx) — seeded files must exist on the volume; idempotent (fixed ULIDs). Unit + Feature tests (MySQL via `tests` service): valid PDF/DOCX, unsupported formats, invalid MIME, disguised/corrupted files, size boundary (exactly max, max+1), metadata persistence, listing + pagination, manual delete, delete nonexistent (404), concurrent delete (two claims → one event), expiration via cleanup (Carbon test time), missing physical file, storage failure handling, retention calculation, filename generation, availability scope.
Acceptance: all tests pass against MySQL; pint/phpstan clean; `make staging` still healthy; seeding twice creates no duplicates.

### Stage 04 — Messaging (parallel with 05; owns `app/Queue`, `app/Jobs`, `app/Mail`, `app/Services/Outbox`, `app/Console/Commands/RelayOutbox.php`, `config/queue.php`, `resources/views/mail/*`, messaging tests, `routes/console.php` schedule entry for relay, compose `queue-worker` command if it needs adjusting)
Deliverables: `ConfirmingRabbitMQQueue`, outbox relay service + command + schedule (10 s), job with retries/backoff + idempotency, Mailable (markdown or blade, contains file name, reason, timestamps), dead-letter queue declaration, structured logging. Tests: unit (payload building, backoff calculation, idempotent consumer skip, nack/timeout → failure recorded), integration with real RabbitMQ (publish+confirm, consume → Mail::fake or Mailpit, retry then DLQ after max tries, broker unavailable → outbox row stays unpublished with attempts++ then recovers after broker returns).
Acceptance: tests pass with real RabbitMQ/MySQL; end-to-end in staging: delete via API → email in Mailpit (`GET /api/v1/messages`) with correct recipient and reason, for both manual and expired (via `/_testing` endpoints); stopping RabbitMQ, deleting, restarting RabbitMQ → email still arrives.

### Stage 05 — Frontend UI (parallel with 04; owns `resources/views/layouts|documents|components`, `resources/js/*`, `resources/css/*`, `DocumentPageController`, web page routes only)
Deliverables: responsive Bootstrap layout with navbar, upload page (file input + drag & drop zone, client-side pre-check of extension/size for UX only, jQuery `$.ajax` with `xhr.upload.onprogress`, progress bar, server error rendering, success card), management page (AJAX table, loading/empty/error/retry states, human size, local-time dates with UTC tooltip, live remaining-time countdown, pagination, Bootstrap modal confirmation, async delete with row removal and alert, page fallback when last item on page deleted). Use `textContent`/`.text()` only — no HTML injection of user data. Selectors exactly as 3.7.
Acceptance: `npm run build` OK; feature tests for page rendering (status 200, contains testids, CSRF meta, Vite tags); pint/phpstan clean.

### Stage 06 — Playwright E2E & affected selection
Deliverables: `playwright.config.ts` (projects chromium/firefox/webkit + mobile viewport; `E2E_BASE_URL`, `E2E_MAILPIT_URL`; HTML report, traces/screenshots on failure; `--project` selection via env), specs under `tests/e2e/` covering every item in MAIN_PROMPT 10.3, helpers for Mailpit API and `/_testing` endpoints, deterministic cleanup between tests (delete via API, Mailpit `DELETE /api/v1/messages`), no fixed sleeps. `scripts/e2e-affected.mjs` + `tests/e2e/affected-map.json` (path globs → specs; global patterns → full suite; logs reasons; full suite when no valid base, nightly, or unknown changes; never empty when app files changed; combine with `--only-changed` for spec-only changes). Unit test for the selector script (node:test). Make targets `test-e2e`, `test-e2e-affected`; E2E runs in the Playwright container on the staging network.
Acceptance: full suite green on chromium in staging (and firefox+webkit executed at least once locally); selector produces expected output for representative diffs (documented).

### Stage 07 — Production deployment
Deliverables: `docker-compose.traefik.yml` (labels on `app` + external network), `docker-compose.traefik-tls.yml`, `docker-compose.traefik-acme.yml`; Makefile selects overrides from env; `scripts/install-docker-rollout.sh` (pinned v0.14, checksum), `scripts/deploy.sh` (validation, `flock` lock, pull, verify the pulled image's OCI revision/version labels match the requested release, start missing infra with `--no-recreate`, migrations once via one-off container from the new image, `docker rollout app` with drain pre-stop hook (`touch /tmp/drain && sleep N`, N > healthcheck interval × retries + request time) so Traefik drops the old container before it stops, FrankenPHP graceful shutdown with adequate `stop_grace_period`, then scheduler and queue-worker recreation, readiness verification, release record in `.deploy/`), `scripts/rollback.sh` (reuses deploy with explicit TAG), smoke test `scripts/smoke-rollout.sh` with a local Traefik (`tests/deploy/`) generating continuous traffic (GET pages, assets, uploads) during rollout; asserts zero failed requests / no 502/503, uploaded files preserved, and the failed-readiness scenario (broken image → deployment exits non-zero, old containers keep serving).
Acceptance: smoke test executed locally and passes; `docker compose config` valid for all three Traefik modes and with Traefik disabled.

### Stage 08 — GitHub Actions
Deliverables: `.github/workflows/ci.yml` (push, pull_request, schedule nightly `0 2 * * *` UTC, workflow_dispatch; concurrency cancel for PR/branch runs only; jobs: lint+analyse, unit, integration, assets, build images once (buildx, GHA cache scopes `app`/`dev`), staging up + migrations/seed verification + readiness, E2E affected (push/PR) or full cross-browser (nightly/dispatch), artifacts (reports, traces, compose logs with secrets filtered), publish to GHCR the **tested** `-app` image (non-PR events only, tags: sha, branch, semver, `latest` on default branch), security audits (`composer audit`, `npm audit`, Trivy) in nightly), `.github/workflows/ghcr-retention.yml` (scheduled + dispatch, dry-run input, keep N recent, keep semver and protected tags, untagged older than 30 days, handle multi-arch/attestations). Workflows call Make targets wherever practical.
Acceptance: `actionlint` (in Docker) passes; every Make target the workflows call was executed locally; limitations (no remote) documented.

### Stage 09 — Documentation
Deliverables: `README.md` (EN) and `README.ru.md` (RU), synchronized, language switch links, every topic of MAIN_PROMPT section 13, Mermaid diagrams (architecture, deletion notification flow), working commands. **Writing process (owner requirement 2026-12-11): `README.ru.md` is written first with the `human-writing` skill (Russian-first natural writing); `README.md` is its English translation (same structure, anchors, tables, diagrams, commands), polished with the same skill's English rules. Stage 09f follows the same order: update Russian first, then re-translate the changed parts.**
Acceptance: every command in the READMEs exists in Makefile/scripts; orchestrator cross-checks content against implementation.

### Final review
Full requirement-by-requirement audit against MAIN_PROMPT, full test suite run (`make ci`, E2E), `FINAL_REVIEW.md`, clean working tree.
