**English** | [Русский](README.ru.md)

# Documents Safe

A web application for storing PDF and DOCX files for a limited time. You upload a file in the browser without a page reload, it stays for 24 hours by default, and then it is deleted automatically. Every deletion, manual or automatic, sends an email notification through RabbitMQ.

![Demo: uploading a DOCX, the document list, deletion with confirmation and the deletion email in Mailpit](docs/demo.gif)

Contents:

1. [Purpose](#purpose)
2. [What is implemented](#features)
3. [Technology stack](#stack)
4. [Architecture](#architecture)
5. [Docker services](#services)
6. [Upload and expiration lifecycle](#lifecycle)
7. [RabbitMQ notifications](#notifications)
8. [Staging installation](#staging)
9. [Production installation](#production)
10. [Make targets](#make-targets)
11. [External databases and the internal-dbs profile](#databases)
12. [Environment variables](#env)
13. [Database initialization](#db-init)
14. [Persistent volumes](#volumes)
15. [Mailpit](#mailpit)
16. [Traefik integration](#traefik)
17. [TLS configuration](#tls)
18. [Frontend asset versioning and caching](#assets)
19. [Running tests](#tests)
20. [Affected E2E test selection](#e2e-affected)
21. [CI/CD](#ci)
22. [GHCR publication](#ghcr)
23. [Image retention policy](#retention)
24. [Updating and rolling back images](#updating)
25. [Troubleshooting](#troubleshooting)
26. [Known limitations and trade-offs](#limitations)

Blocks between `<!-- SYNC: stage-NN -->` and `<!-- /SYNC -->` comments describe parts that were not implemented yet when this text was written. They follow the contracts in `decisions/IMPLEMENTATION_PLAN.md` and must be checked against the code before a release.

<a id="purpose"></a>
## Purpose

The project solves a Middle PHP test assignment: a PDF and DOCX store with automatic deletion after 24 hours, a file management page, and a RabbitMQ notification for every deletion. The assignment is extended to something you can run in production: the app runs on Octane and FrankenPHP, ships as a single Docker image, deploys behind Traefik, and is covered by tests.

The application has no authentication because the assignment did not ask for it. Anyone who opens the address sees every file and can delete any of them. If the address is public, protect it from the outside, for example with basic auth in Traefik.

The project was built with AI agents: Claude Opus 5.5 orchestrated and reviewed, Claude Sonnet 5.5 implemented the stages, and Claude Fable 5.2 acted as an advisor. The prompts, the role split and the reasoning behind the decisions are collected in [`decisions/PROMPTS_AND_REASONING.md`](decisions/PROMPTS_AND_REASONING.md); the project requirements are in [`decisions/MAIN_PROMPT.md`](decisions/MAIN_PROMPT.md).

<a id="features"></a>
## What is implemented

- Asynchronous PDF and DOCX upload through jQuery AJAX with a progress bar. Validation errors and results appear without a page reload.
- Server-side checks: extension, content (file signature and `finfo`), PDF structure, and DOCX inspection that never unpacks to disk. The default size limit is 10 MiB and can be changed.
- Files are stored under a generated `<ulid>.<ext>` name on a private disk. The original name lives only in MySQL metadata.
- The `/documents` page: a paginated list with size, upload date, expiration and a live countdown, and deletion confirmed in a modal. Loading, empty and error states are handled.
- Retention is set by `FILE_RETENTION_SECONDS` (86400 by default). An expired file disappears from the application at once, and the scheduler removes it physically.
- Manual and automatic deletion go through one service. Concurrent attempts to delete the same file produce exactly one event.
- A notification for every deletion through RabbitMQ: transactional outbox, publisher confirms, retries with backoff, and a dead-letter queue.
- Per-IP upload rate limit, CSRF protection, user data rendered only through `.text()`, JSON logs on stderr, and the `/up` and `/health` endpoints.

<a id="stack"></a>
## Technology stack

| Component | Version | Role |
|---|---|---|
| PHP | 8.6.0 (ZTS, from the FrankenPHP image) | runtime |
| Laravel | 13 (framework ^13.46) | application |
| Laravel Octane + FrankenPHP | Octane ^2.27, FrankenPHP 1.14.1 (Caddy 2.11.9) | the only HTTP server: dynamic requests and static files |
| MySQL | 9.7.4 | metadata, outbox |
| Redis | 8.12.2 (AOF) + predis 3.x | cache, sessions, scheduler locks, rate limiter |
| RabbitMQ | 4.4.1 (management) | notification queue |
| vladimir-yuldashev/laravel-queue-rabbitmq | ^15.0.2 | Laravel integration with AMQP |
| Mailpit | v1.35.0 | test SMTP server with a web UI and API (staging) |
| Vite | 8.4.x | frontend build |
| Bootstrap | 5.3.9 (+ Popper 2.11.8) | UI |
| jQuery | 4.1.0 | AJAX and page behavior |
| Playwright | 1.66.0 | E2E tests |
| Node.js | 26.15.0 | image build stage only |
| PHPUnit, Larastan, Pint | PHPUnit 12.5, Larastan 3.16, Pint 1.32 | tests, static analysis (level 6), code style |

Why predis and not phpredis: the phpredis extension does not compile on PHP 8.6 (a build error in `redis_cluster.c`), so every env template sets `REDIS_CLIENT=predis`. Predis is written in PHP and is usually a little slower, which does not matter for this project.

The frontend uses Bootstrap and jQuery, with no Vue, React or Livewire. There are no CDNs: the application serves all of its own files.

<a id="architecture"></a>
## Architecture

All PHP services run from one image. FrankenPHP is the only HTTP server: it serves files from `public/` and passes everything else to an Octane worker. There is no Nginx or PHP-FPM.

<!-- SYNC: stage-04 -->

The diagram shows both Traefik (stage 07) and the outbox relay (stage 04).

```mermaid
flowchart LR
    user(["Browser"]) --> traefik["Traefik (external)"]
    traefik --> app["app: FrankenPHP + Octane, port 8000"]
    app --> mysql[("MySQL")]
    app --> redis[("Redis")]
    app --> files["documents-storage volume"]
    sched["scheduler: schedule:work"] --> mysql
    sched --> files
    sched --> redis
    mysql -. "outbox table" .-> sched
    sched -- "outbox:relay" --> rmq["RabbitMQ"]
    rmq --> worker["queue-worker"]
    worker --> mysql
    worker --> files
    worker --> smtp["SMTP or Mailpit"]
```

<!-- /SYNC -->

<a id="services"></a>
## Docker services

| Service | Where | Responsibility |
|---|---|---|
| `app` | always | Octane on FrankenPHP: pages, JSON API, static files. Publishes hashed assets to a shared volume. The only service with `build:` |
| `scheduler` | always | `php artisan schedule:work`: runs `documents:cleanup` every minute |
| `queue-worker` | always | RabbitMQ consumer, sends the emails |
| `rabbitmq` | always | the official `rabbitmq:4.4.1-management-alpine` image, data in a volume |
| `mysql` | `internal-dbs` profile | `mysql:9.7.4`, utf8mb4 / `utf8mb4_0900_ai_ci` |
| `redis` | `internal-dbs` profile | `redis:8.12.2-alpine`, AOF, password required |
| `init` | staging | one-shot: waits for MySQL, runs `migrate --force` and `StagingSeeder` |
| `mailpit` | staging | mail capture, web UI and API |
| `tests` | `tests` profile, staging | container for lint, analysis and tests (the `dev` target, no bind mount) |

`app`, `scheduler`, `queue-worker` and `init` run from one image. Only `app` has a `build:` section and the others use `${APP_IMAGE}:${IMAGE_TAG}`, so `docker compose build` builds it once. Containers run as the `app` user (UID 1000) with `cap_drop: ALL` and `no-new-privileges`. The MySQL, Redis and RabbitMQ ports are not published. In staging only the application, Mailpit and the RabbitMQ UI are exposed, all on `127.0.0.1`.

Dockerfile targets: `base` (FrankenPHP and extensions) → `vendor` (Composer without dev packages) → `assets` (Node, Vite build) → `app` (the production image, without Node or dev tooling). The `dev` target adds dev dependencies and tests. Dependency layers depend only on lock files, so editing code does not reinstall packages. No `.env` files or secrets enter the image (`.dockerignore`).

<a id="lifecycle"></a>
## Upload and expiration lifecycle

Upload:

1. The browser sends `POST /api/documents` (multipart, an `X-CSRF-TOKEN` header, limited to `UPLOAD_RATE_LIMIT_PER_MINUTE` per IP).
2. The server checks the extension, the exact size in bytes, and the content. The type comes from the signature (`%PDF-`, `PK\x03\x04`) and `finfo` has to agree. The extension in the name must match the detected type. The MIME type from the client is ignored.
3. A DOCX is inspected through `ZipArchive` without unpacking: at most `DOCX_MAX_ENTRIES` entries, at most `DOCX_MAX_UNCOMPRESSED_BYTES` in total, a compression ratio of at most 100:1 for entries over 1 MiB, no `..` in paths, no encryption or macros, and `[Content_Types].xml` and `word/document.xml` must be present.
4. The file is streamed to disk as `<ulid>.<ext>`, then a row is inserted into `documents`. If the insert fails, the file is removed.

The size limit has one source, `UPLOAD_MAX_BYTES`. At container start it produces `upload_max_filesize` (+1 MiB), `post_max_size` and the Caddy request body limit (+2 MiB). A file slightly over the limit still reaches Laravel and gets a clear message, while anything more than 2 MiB over is answered with 413 by Caddy before PHP sees it.

Expiration. A file is active while `deleted_at IS NULL AND expires_at > now()`. This condition is part of every read and delete query, so after `expires_at` the file leaves the list and can no longer be deleted manually, without waiting for the cleanup. The scheduler removes it physically:

| | Logical expiration | Physical cleanup |
|---|---|---|
| What it is | the moment `expires_at` = `uploaded_at` + `FILE_RETENTION_SECONDS` | the `documents:cleanup` command |
| When | exactly on time | every minute (`withoutOverlapping(10)`, `onOneServer()`) |
| Effect | the file is unavailable to the application | the file is deleted from disk, the row is marked, the event is written to the outbox |

Between two cleanup runs an expired file may stay on disk for up to a minute, but the application no longer serves or lists it. The cleanup interval does not change the retention period, only how soon the disk space is freed.

Deletion (one service for both manual and automatic deletion):

1. A transaction runs a conditional `UPDATE documents SET deleted_at, deletion_reason WHERE id = ? AND deleted_at IS NULL` (plus `expires_at <= now` for `expired` and `expires_at > now` for `manual`). Zero affected rows means the document is not found or already deleted: no event, and the API answers 404.
2. The same transaction inserts a row into `document_deletion_events`. The unique `document_id` prevents a second event for the same file.
3. After the commit the file is deleted (a missing file counts as success) and `purged_at` is set. If deleting fails, the error is logged and the next `documents:cleanup` run retries rows with `deleted_at IS NOT NULL AND purged_at IS NULL`.

MySQL cannot roll back the file system or the broker, so the order is: first the record of intent in the database, then the file, then, independently of the request, publication of the outbox event.

<!-- SYNC: stage-03b -->

One `documents:cleanup` run handles one batch of `CLEANUP_BATCH_SIZE` expired files (100 by default), then the same number of rows for retrying physical deletion. If more files expire per minute than that, the physical cleanup backlog grows. Stage 03b changes this to a loop over batches within a time budget shorter than the schedule interval.

<!-- /SYNC -->

<a id="notifications"></a>
## RabbitMQ notifications

<!-- SYNC: stage-04 -->

The delete request knows nothing about RabbitMQ or SMTP. It only writes an event to the outbox, so an unavailable broker or mail server neither breaks deletion nor loses notifications.

```mermaid
sequenceDiagram
    autonumber
    participant C as Browser or cleanup command
    participant A as app / DocumentDeletionService
    participant DB as MySQL
    participant R as outbox relay (scheduler)
    participant Q as RabbitMQ, notifications queue
    participant W as queue-worker
    participant M as Laravel Mail, Mailpit

    C->>A: DELETE /api/documents/:id or expiry
    A->>DB: transaction: claim the document and insert the outbox row
    A->>A: delete the file, set purged_at
    A-->>C: 204
    loop every 10 seconds
        R->>DB: select unpublished rows FOR UPDATE SKIP LOCKED
        R->>Q: persistent message
        Q-->>R: publisher confirm
        R->>DB: published_at
    end
    alt broker unavailable or no confirm
        R->>DB: attempts + 1, next_attempt_at by backoff, last_error
    end
    Q->>W: message
    W->>DB: event already handled? (notification_deliveries)
    W->>M: send the email
    W->>DB: record event_id
    W-->>Q: ack
    alt job fails
        W-->>Q: retry after 10, 30, 60, 120 s
        Q->>Q: after 5 attempts to notifications.failed
    end
```

What is guaranteed:

- The event appears in `document_deletion_events` in the same transaction that marks the deletion. Either both exist or neither does.
- `outbox:relay` publishes outbox events with publisher confirms and sets `published_at` only after the broker confirms. On failure `attempts` grows and `next_attempt_at` moves by capped exponential backoff. Publishing never gives up: failures are logged at the `error` level.
- The `notifications` queue is durable, messages are persistent, and the consumer acknowledges them explicitly. A failed delivery is retried up to 5 times with pauses of 10, 30, 60 and 120 seconds, after which the message goes to the durable `notifications.failed` queue.
- The consumer skips an event whose `event_id` is already in `notification_deliveries`.
- On SIGTERM the worker finishes the current job and exits with code 0.

Delivery guarantee: at-least-once from the outbox to the email. If the worker crashes after sending the email but before writing to `notification_deliveries`, the event is delivered again and the email is sent twice. The system does not promise exactly one email. The recipient comes from `NOTIFICATION_EMAIL`, and an empty value causes an explicit error in the log.

Tunable settings: `RABBITMQ_QUEUE`, `RABBITMQ_CONFIRM_TIMEOUT`, `OUTBOX_BATCH_SIZE`. In `docker-compose.yml` the consumer starts with `php artisan rabbitmq:consume rabbitmq --queue=notifications --tries=5 --timeout=60 --max-time=3600 --sleep=1`. The process exits by itself once an hour and Compose restarts it, which bounds memory growth.

<!-- /SYNC -->

<a id="staging"></a>
## Staging installation

Staging is self-contained: the application, scheduler, RabbitMQ, the consumer, MySQL, Redis and Mailpit in one Compose project, `documents-safe-staging`. You need Docker with Compose v2, GNU make and bash. Nothing else goes on the host: no PHP, Composer, Node.js, MySQL, Redis or RabbitMQ.

```bash
git clone <repository-url> documents-safe-service
cd documents-safe-service
make staging
```

`make staging` generates `APP_KEY` (once, into the git-ignored `.env.staging.local`), builds the image, runs `init` (migrations and the seeder), starts the other services, and waits until they are healthy. At the end it prints the addresses:

| What | Address |
|---|---|
| Application | http://127.0.0.1:8080 |
| Mailpit | http://127.0.0.1:8025 |
| RabbitMQ management | http://127.0.0.1:15672 |

The RabbitMQ login and password are in `.env.staging` (`RABBITMQ_USER`, `RABBITMQ_PASSWORD`) and are throwaway test values. Change the ports with `STAGING_HTTP_PORT`, `MAILPIT_UI_PORT` and `RABBITMQ_UI_PORT`.

The same without make:

```bash
make staging-key
docker compose --env-file .env.staging --env-file .env.staging.local \
  -p documents-safe-staging -f docker-compose.yml -f docker-compose.staging.yml \
  up -d --build --wait
```

Check it:

```bash
curl -fsS http://127.0.0.1:8080/up
curl -fsS http://127.0.0.1:8080/health
make staging-status
```

`/health` returns `{"status":"ok","checks":{"database":"ok","redis":"ok","storage":"ok"}}`. RabbitMQ is deliberately not part of this check: an unreachable broker should not take the application out of rotation.

Windows. There is no `make` or bash there, so run the commands from WSL (Debian, for example) with Docker Desktop integration enabled for that distribution:

```powershell
wsl -d Debian -- bash -lc 'cd "/mnt/c/Users/me/my projects/documents-safe-service" && make staging'
```

Quote a path with spaces inside `bash -lc`. It is better to keep the repository on the WSL file system (for example in `~/`), because the build context is sent faster from there than from `/mnt/...`.

Stopping and cleaning up: `make staging-stop` removes the containers and keeps the volumes, and `make staging-destroy` also removes the volumes (database, files).

<a id="production"></a>
## Production installation

<!-- SYNC: stage-07 -->

Production runs from an image published to GHCR, behind an existing external Traefik. Nothing is built on the server.

Requirements: Docker with Compose v2, the [`docker-rollout`](https://github.com/wowu/docker-rollout) plugin v0.14, an external Traefik with the Docker provider and a shared network, and MySQL and Redis (external or the `internal-dbs` profile).

```bash
cp .env.example .env
# fill in every CHANGE_ME value, set APP_IMAGE, IMAGE_TAG, APP_URL, TRAEFIK_* and NOTIFICATION_EMAIL
make install-rollout
make production
```

`make production` validates `.env` and the Compose configuration, fills an empty `APP_KEY` in place, and starts the missing infrastructure and the application. The production `app` service publishes no ports and has no fixed `container_name`, which `docker rollout` requires. Migrations are a separate step (`make production-migrate`), and the seeder never runs in production.

Pin the image with an immutable tag (a release or a commit SHA), not `latest`. The rollout and rollback procedure is in [Updating and rolling back images](#updating).

<!-- /SYNC -->

<a id="make-targets"></a>
## Make targets

`make help` prints the list with descriptions. Variables you can override: `STAGING_ENV_FILE`, `PROD_ENV_FILE`, `STAGING_PROJECT`, `PROD_PROJECT`, `IMAGE_TAG`, `TEST_IMAGE` and `SERVICE` (for logs). Example: `make staging-logs SERVICE=queue-worker`.

| Target | What it does |
|---|---|
| `make help` | shows the list of targets |
| `make staging` | builds the image, runs `init` and the stack, waits for healthy, prints the addresses |
| `make staging-key` | creates `APP_KEY` in `.env.staging.local`, never overwrites an existing one |
| `make staging-build` | builds the application image once |
| `make staging-deploy` | rebuilds and recreates all containers (volumes stay) |
| `make staging-stop` | stops and removes containers, volumes stay |
| `make staging-destroy` | the same, and removes the volumes |
| `make staging-logs` | follows the logs (`SERVICE=app` for one service) |
| `make staging-status` | shows services and their state |
| `make staging-migrate` | runs migrations |
| `make staging-seed` | runs the idempotent `StagingSeeder` |
| `make test-image` | builds the test image (the `dev` target) |
| `make test-unit` | unit tests |
| `make test-integration` | Feature and Integration tests against MySQL (`documents_test`) |
| `make test` | image build, unit and integration |
| `make lint` | `pint --test` |
| `make analyse` | PHPStan (Larastan) |
| `make ci` | local CI: lint, analyse, unit, integration |

<!-- SYNC: stage-06 -->

| Target | What it does |
|---|---|
| `make test-e2e` | the full Playwright suite in a container on the staging network |
| `make test-e2e-affected` | only the specs affected by the changes (see [affected E2E test selection](#e2e-affected)) |

<!-- /SYNC -->

<!-- SYNC: stage-07 -->

| Target | What it does |
|---|---|
| `make production` | prepares and starts production |
| `make production-deploy` | zero-downtime release of a new version (`docker rollout`) |
| `make production-rollback TAG=<tag>` | rolls back to a published tag or SHA |
| `make production-pull` | pulls images from GHCR |
| `make production-stop` | stops production |
| `make production-logs` | container logs |
| `make production-status` | service status |
| `make production-migrate` | production migrations |
| `make install-rollout` | installs the pinned `docker-rollout` plugin version |
| `make smoke-rollout` | a smoke test of the rollout under continuous traffic |

The complex logic lives in `scripts/*.sh`: they exit with meaningful codes, need no input, and never print secrets.

<!-- /SYNC -->

<a id="databases"></a>
## External databases and the internal-dbs profile

By default `docker-compose.yml` starts neither MySQL nor Redis, and the application connects to the servers in `DB_HOST` and `REDIS_HOST`. The `depends_on` entries for `mysql` and `redis` are marked `required: false`, so the configuration is valid without the profile. You can check both forms:

```bash
docker compose --env-file .env.example -f docker-compose.yml config -q
COMPOSE_PROFILES=internal-dbs docker compose --env-file .env.example -f docker-compose.yml config -q
```

An external server. In `.env` set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` and `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, and leave `COMPOSE_PROFILES` empty. You need MySQL 8.0 or newer because the schema uses the `utf8mb4_0900_ai_ci` collation. The project has only been tested on MySQL 9.7. The account needs rights to create and alter tables in its own database. Time is stored in UTC and the connection sets `+00:00` itself.

Bundled databases. `COMPOSE_PROFILES=internal-dbs` starts `mysql` and `redis` with named volumes. In that case `DB_HOST=mysql` and `REDIS_HOST=redis`. MySQL gets its database and user from `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`, while the root password is random and never reaches the application environment. Redis runs with `--appendonly yes` and refuses to start with an empty `REDIS_PASSWORD`. Staging always enables this profile.

<a id="env"></a>
## Environment variables

One env file feeds both Compose interpolation (`--env-file`) and the application containers (`env_file`). The templates are `.env.example` (production, fill in the `CHANGE_ME` values) and `.env.staging` (ready to use, throwaway credentials). The rules: no spaces around `=`, no comments after a value, and no `$` in values (Compose treats it as a substitution). Only `config/*.php` reads the variables, and `env()` is never called elsewhere.

Compose and image:

| Variable | Default | Purpose |
|---|---|---|
| `APP_ENV_FILE` | `.env` | the env file loaded into containers |
| `COMPOSE_PROJECT_NAME` | `documents-safe` | project name (staging: `documents-safe-staging`) |
| `COMPOSE_PROFILES` | empty | `internal-dbs` starts MySQL and Redis |
| `APP_IMAGE` | `ghcr.io/OWNER/documents-safe-app` | image name (staging: `documents-safe-app`) |
| `IMAGE_TAG` | `CHANGE_ME` | image tag (staging: `staging`) |

Laravel and Octane:

| Variable | Default | Purpose |
|---|---|---|
| `APP_NAME`, `APP_URL` | `Documents Safe`, `https://documents.example.com` | name and public address |
| `APP_ENV`, `APP_DEBUG` | `production`, `false` | environment and debug mode |
| `APP_KEY` | empty | encryption key, generated by `scripts/ensure-app-key.sh` |
| `APP_TIMEZONE` | `UTC` | application time zone |
| `LOG_CHANNEL`, `LOG_LEVEL` | `stderr`, `info` | JSON logs on stderr |
| `TRUSTED_PROXIES` | RFC 1918 private ranges | CIDRs of proxies whose `X-Forwarded-*` headers are trusted |
| `OCTANE_SERVER` | `frankenphp` | Octane server |
| `OCTANE_WORKERS` | `4` (staging 2) | workers per container, roughly 50-100 MB each, `auto` is allowed |
| `OCTANE_MAX_REQUESTS` | `500` | a worker restarts after this many requests |
| `CADDY_LOG_LEVEL` | `INFO` | Caddy log level |

Documents:

| Variable | Default | Purpose |
|---|---|---|
| `DOCUMENTS_DISK` | `documents` | disk for files (root `storage/app/private`) |
| `UPLOAD_MAX_BYTES` | `10485760` | maximum file size, the PHP and Caddy limits derive from it |
| `FILE_RETENTION_SECONDS` | `86400` | retention period |
| `DOCUMENTS_PER_PAGE` | `10` | list page size |
| `CLEANUP_BATCH_SIZE` | `100` | cleanup batch size |
| `OUTBOX_BATCH_SIZE` | `100` | outbox publishing batch size |
| `UPLOAD_RATE_LIMIT_PER_MINUTE` | `30` | uploads per minute per IP |
| `DOCX_MAX_ENTRIES` | `1000` | entry limit in a DOCX |
| `DOCX_MAX_UNCOMPRESSED_BYTES` | `104857600` | uncompressed size limit of a DOCX |
| `TESTING_ENDPOINTS_ENABLED` | `false` | internal `/_testing/*` routes (staging only, never registered in production) |
| `ASSET_RETAIN_RELEASES` | `5` | how many recent asset builds stay in the shared volume |

MySQL and Redis:

| Variable | Default | Purpose |
|---|---|---|
| `DB_CONNECTION` | `mysql` | driver |
| `DB_HOST`, `DB_PORT` | `mysql.example.com`, `3306` | server (`mysql` for internal-dbs) |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `documents`, `documents`, `CHANGE_ME` | database and account |
| `DB_CHARSET`, `DB_COLLATION` | `utf8mb4`, `utf8mb4_0900_ai_ci` | character set |
| `DB_CONNECT_TIMEOUT` | `5` | connection timeout, seconds |
| `REDIS_CLIENT` | `predis` | client |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | `redis.example.com`, `6379`, `CHANGE_ME` | server (`redis` for internal-dbs) |
| `CACHE_STORE`, `SESSION_DRIVER` | `redis` | cache and sessions |

RabbitMQ and email:

| Variable | Default | Purpose |
|---|---|---|
| `QUEUE_CONNECTION` | `rabbitmq` | queue connection |
| `RABBITMQ_HOST`, `RABBITMQ_PORT` | `rabbitmq`, `5672` | broker |
| `RABBITMQ_USER`, `RABBITMQ_PASSWORD` | `documents`, `CHANGE_ME` | account |
| `RABBITMQ_VHOST`, `RABBITMQ_QUEUE` | `/`, `notifications` | vhost and queue |
| `RABBITMQ_HEARTBEAT`, `RABBITMQ_CONFIRM_TIMEOUT` | `30`, `5` | heartbeat and publisher confirm wait, seconds |
| `NOTIFICATION_EMAIL` | `CHANGE_ME@example.com` | notification recipient |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT` | `smtp`, `smtp.example.com`, `587` | SMTP (staging: `mailpit`, `1025`) |
| `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` | `CHANGE_ME`, `CHANGE_ME`, `null` | `smtps` for implicit TLS on port 465 |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `no-reply@example.com`, `Documents Safe` | sender |

Traefik (details in the [Traefik section](#traefik)):

| Variable | Default | Purpose |
|---|---|---|
| `TRAEFIK_ENABLED` | `false` | enable labels and the external network |
| `TRAEFIK_ROUTER_NAME` | `documents-safe` | router name |
| `TRAEFIK_DOMAIN` | `documents.example.com` | domain |
| `TRAEFIK_NETWORK` | `traefik` | Traefik's external Docker network |
| `TRAEFIK_ENTRYPOINTS` | `web` | entrypoints |
| `TRAEFIK_TLS_ENABLED` | `false` | HTTPS |
| `TRAEFIK_CERT_RESOLVER` | empty | ACME resolver, empty means no ACME |

Staging only: `STAGING_HTTP_PORT` (8080), `MAILPIT_UI_PORT` (8025) and `RABBITMQ_UI_PORT` (15672), all bound to `127.0.0.1`.

<a id="db-init"></a>
## Database initialization

In staging this is done by the one-shot `init` service from the same image. It waits for a healthy MySQL, then runs `php artisan migrate --force` and `php artisan db:seed --class=StagingSeeder --force`. `app`, `scheduler` and `queue-worker` start only after it finishes successfully (`service_completed_successfully`), so migrations run once per start instead of in every container. `migrate:fresh` is never called.

`StagingSeeder` creates two documents with fixed ULIDs and real files (`sample.pdf`, `sample.docx`) on the `documents-storage` volume. It is idempotent: if a row with that id exists in any state, nothing happens. Repeated runs therefore create no duplicates, and demo files that were deleted or expired do not come back until the database volume is recreated.

To run them by hand use `make staging-migrate` and `make staging-seed`. `DatabaseSeeder` calls the staging seeder only outside production. Production has no `init` service, so seeders do not run there.

<a id="volumes"></a>
## Persistent volumes

| Volume | Mounted at | Used by |
|---|---|---|
| `documents-storage` | `/app/storage/app/private` | `app`, `scheduler`, `queue-worker`, `init` |
| `static-assets` | `/app/public/build/assets` | `app` |
| `mysql-data` | `/var/lib/mysql` | `mysql` |
| `redis-data` | `/data` | `redis` |
| `rabbitmq-data` | `/var/lib/rabbitmq` | `rabbitmq` |

The volumes are named, and Docker prefixes them with the project name (`documents-safe-staging_documents-storage` and so on). A restart, `--force-recreate` or an image update leaves them alone. Data is lost only with `make staging-destroy` or `docker compose down -v`. Uploaded files never live in a container's writable layer.

<a id="mailpit"></a>
## Mailpit

Mailpit is part of staging and captures all outgoing mail. The application reaches its SMTP server as `mailpit:1025` inside the Compose network, and that port is not published. The web UI and the REST API listen on `127.0.0.1:8025`.

- UI: http://127.0.0.1:8025
- List messages: `curl -s http://127.0.0.1:8025/api/v1/messages`
- Empty the mailbox: `curl -s -X DELETE http://127.0.0.1:8025/api/v1/messages`

Staging never sends mail outside the stack. The recipient comes from `NOTIFICATION_EMAIL` (`admin@documents-safe.test` in staging).

<!-- SYNC: stage-04 -->

To check the whole chain, empty the mailbox (`curl -s -X DELETE http://127.0.0.1:8025/api/v1/messages`), delete a file with the button on http://127.0.0.1:8080/documents, and look at the messages (`curl -s http://127.0.0.1:8025/api/v1/messages`).

A few seconds later the mailbox holds an email with the file name, the reason (`manual` or `expired`) and the upload and deletion times. To expire a file without waiting a day, use the internal staging endpoints `POST /_testing/documents/<id>/expire` and `POST /_testing/cleanup`. If RabbitMQ was stopped, the email arrives after it starts again.

<!-- /SYNC -->

<a id="traefik"></a>
## Traefik integration

<!-- SYNC: stage-07 -->

The application is designed to run behind an existing external Traefik. Docker provider labels go on the `app` service, and everything is configured with `TRAEFIK_ENABLED`, `TRAEFIK_ROUTER_NAME`, `TRAEFIK_DOMAIN`, `TRAEFIK_NETWORK`, `TRAEFIK_ENTRYPOINTS`, `TRAEFIK_TLS_ENABLED` and `TRAEFIK_CERT_RESOLVER`.

Compose has no conditional interpolation, so the labels live in separate override files and the Makefile picks the right ones from the env values: `docker-compose.traefik.yml` (labels and the external network), `docker-compose.traefik-tls.yml` (HTTPS) and `docker-compose.traefik-acme.yml` (HTTPS with an automatic certificate). With `TRAEFIK_ENABLED=false` no external network is needed, so local and staging runs work without Traefik.

What matters behind a proxy:

- The production `app` publishes no ports, and traffic arrives only through Traefik on the `TRAEFIK_NETWORK` network.
- Laravel trusts `X-Forwarded-*` only from addresses in `TRUSTED_PROXIES`. Narrow the value to the Traefik network subnet if you know it.
- Traefik sends traffic to healthy containers. The `app` healthcheck calls `/health` and fails once the file `/tmp/drain` exists in the container. That is how an old container leaves rotation during a rollout.

<!-- /SYNC -->

<a id="tls"></a>
## TLS configuration

<!-- SYNC: stage-07 -->

TLS terminates at Traefik. Inside, FrankenPHP listens on plain HTTP on port 8000 and requests no certificates (`auto_https off`). Three modes are supported:

| Mode | Variables |
|---|---|
| HTTP without TLS | `TRAEFIK_TLS_ENABLED=false`, `TRAEFIK_CERT_RESOLVER` empty |
| HTTPS with an existing certificate | `TRAEFIK_TLS_ENABLED=true`, `TRAEFIK_ENTRYPOINTS=websecure`, `TRAEFIK_CERT_RESOLVER` empty |
| HTTPS with an automatic certificate (ACME) | `TRAEFIK_TLS_ENABLED=true`, `TRAEFIK_ENTRYPOINTS=websecure`, `TRAEFIK_CERT_RESOLVER=<resolver name from the Traefik configuration>` |

The resolver labels are added only in ACME mode. For HTTPS also set `OCTANE_HTTPS=true` and `APP_URL=https://…` so Laravel builds links with the https scheme.

<!-- /SYNC -->

<a id="assets"></a>
## Frontend asset versioning and caching

Vite bundles Bootstrap, jQuery, CSS and JavaScript into `public/build/assets/` with a content hash in the file name (`app-DgNAE5od.js`), and Blade links the files through the manifest. Any change to a resource changes its name, so there is no cache to invalidate by hand.

Caddy sets the headers:

- `/build/assets/*` gets `Cache-Control: public, max-age=31536000, immutable`, but only when the file exists. A missing file (during a rollout, for example) answers 404 with `no-cache, private`, so that response is never cached as immutable.
- HTML and JSON responses keep the headers Laravel set (`no-cache, private`).
- `zstd` and `gzip` compression is on.

To check:

```bash
asset=$(curl -s http://127.0.0.1:8080/ | grep -o '/build/assets/[^"]*\.js' | head -n 1)
curl -sI -H 'Accept-Encoding: gzip' "http://127.0.0.1:8080$asset"
```

The manifest and the compiled files always come from one build: Vite runs in the `assets` stage of the same Dockerfile, and `manifest.json` stays inside the image. The hashed files themselves sit in the image outside the web root (`/app/build-assets`), and at startup `app` copies them into the shared `static-assets` volume (without overwriting, through a temporary name). So during a rollout, when the old and the new container are both alive, either one can serve the other version's assets. Each start also stores a copy of its manifest in the volume (`.manifests/<revision>-<digest>.json`), and files that none of the last `ASSET_RETAIN_RELEASES` manifests reference are removed. Copying runs under `flock`, so two containers starting at the same time do not interfere.

<a id="tests"></a>
## Running tests

Every check runs in the `tests` container, built from the `dev` target: the sources and dev dependencies are baked into the image and no bind mount is used. That keeps PHP from crawling on the Windows and WSL file systems. The layers are ordered so that a code change rebuilds only the source copy and the autoloader, and `composer install` runs only when a lock file changes.

```bash
make test-unit          # unit tests, no services needed
make test-integration   # Feature and Integration against MySQL, Redis and RabbitMQ of the staging stack
make lint               # pint --test
make analyse            # phpstan, level 6
make test               # build the image once, then unit and integration
make ci                 # build the image once, then lint, analyse, unit, integration
```

The aggregate targets (`test`, `ci`) build the test image once and pass `SKIP_BUILD=1` to the steps. Run them without `-j`, because the image has to exist before the first step. The image name is set by `TEST_IMAGE` (`documents-safe-dev:local` by default).

The tests never touch staging data. They use the `documents_test` database (created by `docker/mysql/init/01-test-database.sql` when the MySQL volume is first initialized) and Redis database 15, keep cache and sessions in memory, and run the queue synchronously. Tests that need the broker or Redis use the real services of the stack.

<!-- SYNC: stage-03b -->

Parallel runs: the Unit, Feature and Integration suites run through `php artisan test --parallel` (the process count defaults to the number of cores), and each process gets its own database `documents_test_test_N`. Timings of `make lint`, `make analyse`, `make test-unit`, `make test-integration` and `make ci` on a cold and a warm cache come from `decisions/STAGE_03B_DECISIONS.md`.

<!-- /SYNC -->

<!-- SYNC: stage-06 -->

The Playwright E2E tests (`make test-e2e`, `make test-e2e-affected`) run in a container with the `mcr.microsoft.com/playwright:v1.66.0-noble` image on the staging network. They cover navigation, PDF and DOCX upload with progress, validation errors, the list, deletion with confirmation and cancellation, automatic expiration, pagination, responsive layouts, and the emails in Mailpit through the real RabbitMQ and consumer. There is no day-long wait: the `/_testing/*` endpoints create the expiry. The full suite runs in Chromium, Firefox and WebKit, and the nightly run goes through all three.

<!-- /SYNC -->

<a id="e2e-affected"></a>
## Affected E2E test selection

On push, only the E2E specs a change could affect are run, not all of them. The choice is made by `scripts/e2e-affected.mjs` (Node 24+, no npm packages) from the map in `tests/e2e/affected-map.json`.

Why a map and not `--only-changed` alone: Playwright builds its import graph from TypeScript only, so a change to a controller, a migration or a Blade template is invisible to it. The knowledge about PHP and the frontend therefore lives in the map, and `--only-changed` applies only to E2E code outside `tests/e2e/support/**` and `tests/e2e/specs/**`.

The script compares `HEAD` with the merge base and assigns every changed file to a rule in the map (the first match wins, and the ignore list is checked before the rules). The result is one of three modes:

| Mode | When |
|---|---|
| `full` | run every spec |
| `subset` | run the listed specs, and with `only_changed` also `--only-changed` |
| `none` | skip E2E: only ignored files changed (documentation, PHPUnit tests, style config, the selector itself) |

Example rules: `resources/views/documents/index.blade.php` selects the list, delete, expiration, navigation and responsive specs. `resources/js/upload.js` selects the upload and responsive specs. Migrations, models, `config/**`, `routes/**`, Docker files, the Makefile, workflows and lock files select the whole suite.

The script falls back to `full` when:

- the event is `schedule` or `workflow_dispatch` (the nightly run is always full);
- the base ref is missing or is the all-zero SHA of a new branch, there is no merge base (a shallow clone), or `git diff` fails;
- a file matches no rule or matches an `ALL` rule;
- the change set is empty (skipping E2E on a push to `main` without a base would be wrong);
- a spec file or a shared helper was deleted;
- the map points to a spec that is not on disk.

If only E2E helpers outside `support/**` changed, `--only-changed` remains, and a mistake in the map itself ends the script with exit code 2. The script is not silent: it logs the base, every file with its rule and reason, the final mode and the spec list to stderr. In `full` mode an empty `specs` means "run everything", not "skip".

To run it by hand (in a container, no host Node needed):

```bash
printf 'resources/js/upload.js\n' | docker run --rm -i -v "$PWD:/app" -w /app node:26.15.0-alpine \
  node scripts/e2e-affected.mjs --files - --format json
```

While the repository has no spec files, every real run ends in `full`, because the selector treats a missing spec as drift in the map. The selector's own tests:

```bash
docker run --rm -v "$PWD:/app" -w /app node:26.15.0-alpine \
  sh -c 'apk add --no-cache git >/dev/null && git config --global --add safe.directory "*" && node --test scripts/tests/'
```

<a id="ci"></a>
## CI/CD

<!-- SYNC: stage-08 -->

The workflow `.github/workflows/ci.yml` runs on `push`, `pull_request`, `workflow_dispatch` and on a nightly schedule at `0 2 * * *` UTC. Branches and pull requests have `concurrency` that cancels superseded runs, and image publication is never cancelled.

Jobs run in parallel where they can and call the same make targets you use locally:

1. checkout with enough history to pick the affected specs;
2. dependency installation with caching;
3. Pint and PHPStan (`make lint`, `make analyse`);
4. unit and integration tests (`make test-unit`, `make test-integration`);
5. frontend and image builds with Buildx, with separate GitHub Actions cache scopes for `app` and `dev`;
6. staging startup, migration and seeder checks, and `/health`;
7. E2E: the affected specs on push and pull requests, the full cross-browser suite nightly and on `workflow_dispatch`;
8. reports, traces, screenshots and Compose logs as artifacts, without secrets;
9. publishing the image to GHCR only after the tests pass and never for pull requests;
10. nightly, additionally `composer audit`, `npm audit` and a Trivy image scan.

CI uses the same staging as local work and the same image for every service.

<!-- /SYNC -->

<a id="ghcr"></a>
## GHCR publication

<!-- SYNC: stage-08 -->

One custom image is published: `ghcr.io/<owner>/<repository>-app`. MySQL, Redis, RabbitMQ and Mailpit come from the official images and are not republished. Tags: the commit SHA (immutable), a semantic version, the branch name, and `latest` only for validated builds of the default branch. `GITHUB_TOKEN` gets explicit, minimal permissions, and pull requests have no publishing or registry access. The image carries the `org.opencontainers.image.revision` and `org.opencontainers.image.version` labels, which `make production-deploy` uses to confirm that the pulled tag is the requested release.

<!-- /SYNC -->

<a id="retention"></a>
## Image retention policy

A separate workflow, `.github/workflows/ghcr-retention.yml` (the logic is in `scripts/ghcr-retention.mjs`), cleans up old package versions. It runs on Sundays at 03:17 UTC and on demand. By default it only logs what it would delete.

| Version | Rule |
|---|---|
| tag `latest`, stable semver (`vX.Y.Z`, `X.Y.Z`) | always kept |
| a tag matching `protected_tags_regex` (`prod`, `production`, `release`, `rollback`, `deploy` and variants) | always kept |
| untagged | deleted when older than 30 days |
| temporary tags (`pr-*`, `tmp-*`, `cache-*` and similar) | deleted when older than 30 days |
| other tags (SHA, branches, pre-releases) | the 10 newest are kept, the rest are deleted only if they are also older than 30 days |
| a version referenced by a kept one | kept |

Multi-platform manifests and attestations (provenance, SBOM) are protected: the script reads the manifests of kept versions and does not touch the versions they reference. If any manifest cannot be read, the run stops before the first deletion.

Workflow parameters: `dry_run` (`true` by default), `keep_recent`, `untagged_max_age_days` and `protected_tags_regex`. For scheduled runs the repository variables `GHCR_RETENTION_KEEP_RECENT`, `GHCR_RETENTION_UNTAGGED_MAX_AGE_DAYS`, `GHCR_RETENTION_PROTECTED_TAGS_REGEX` and `GHCR_RETENTION_TEMPORARY_TAGS_REGEX` take their place. Scheduled runs stay in dry-run mode until the variable `GHCR_RETENTION_DRY_RUN` equals `false`.

```bash
gh workflow run ghcr-retention.yml -f dry_run=true
gh run watch
gh run view --log                                      # KEEP and REMOVE lines, summary
gh variable set GHCR_RETENTION_DRY_RUN --body false    # enable deletion for scheduled runs
```

Review the dry run first. Do not set `untagged_max_age_days=0`: it would immediately delete child versions of an image that is being published right now. Deleting with `GITHUB_TOKEN` requires the package to grant the repository the Admin role, which packages published by this repository's workflow get by default.

<a id="updating"></a>
## Updating and rolling back images

Staging is rebuilt from the working tree: `make staging-deploy` recreates all containers and keeps the volumes. For incompatible schema changes use `make staging-destroy`, see [Troubleshooting](#troubleshooting).

<!-- SYNC: stage-07 -->

Production is updated with:

```bash
make production-deploy IMAGE_TAG=<tag-or-SHA>
```

The script runs these steps in order and stops at the first error:

1. validates the env and the Compose configuration;
2. takes a lock (`flock`), so two rollouts cannot run at once;
3. pulls the image from GHCR and compares its `revision` and `version` labels with the requested release;
4. starts missing services without recreating existing ones (`--no-recreate`);
5. runs migrations once, in a one-off container from the new image;
6. rolls out `app` through `docker rollout`: the new container has to become healthy, the old one is taken out of rotation (its healthcheck fails after `touch /tmp/drain`), waits for running requests, uploads included, and then stops;
7. recreates `scheduler` and `queue-worker`: the scheduler without overlapping runs, the worker after its current job finishes;
8. verifies readiness and records the release in `.deploy/` for rollback.

MySQL, Redis and RabbitMQ are not restarted in a normal rollout. If the new container fails its healthcheck, the rollout exits with a non-zero code and the old containers keep serving.

Rollback:

```bash
make production-rollback TAG=<tag-or-SHA>
```

It uses the same mechanism and the same image checks. It does not roll migrations back. The schema therefore has to work with both the old and the new application version: potentially incompatible changes ship in two releases following expand and contract, and destructive migrations are not part of an ordinary rollout. If a migration did change the schema incompatibly, rolling back the image may need manual work in the database.

Zero downtime is something `make smoke-rollout` has to prove: it sends pages, assets and uploads during a rollout and checks for 502 and 503 responses, preserved files, and the behavior with a broken image.

<!-- /SYNC -->

<a id="troubleshooting"></a>
## Troubleshooting

An old staging volume after migration changes. If migrations were rewritten retroactively, `init` may fail with `table already exists`, and `make test-integration` reports that the `mysql-data` volume predates `docker/mysql/init`. Run `make staging-destroy`, then `make staging`. This deletes the staging data.

`$` in env files. Compose treats `$` as the start of a substitution and mangles the value. Do not use it in passwords or other env file values.

Port in use. A message like `address already in use` means 8080, 8025 or 15672 is taken. Set other ports for the run:

```bash
STAGING_HTTP_PORT=18080 MAILPIT_UI_PORT=18025 make staging
```

`APP_URL` in `.env.staging` stays `http://localhost:8080`, so change it if you need absolute links.

Not enough memory in Docker Desktop. Containers with exit code 137 in `make staging-status` were killed by the OOM killer. Raise the memory limit in Docker Desktop settings or lower `OCTANE_WORKERS` in `.env.staging`. Do not keep several stacks running at once.

A path with a space in WSL. Without quotes `cd /mnt/c/my projects/...` breaks on the space. Quote the path inside `bash -lc '...'`, as in the example in the [staging](#staging) section. If PowerShell cannot find `make`, run the command through `wsl`.

`up --wait init` fails with `init exited (0)`. The one-shot service exits normally, but Compose treats that as an error when `init` is the only service named. Start the whole stack (`make staging`) instead of `init` alone.

`/health` answers 503. The response body shows which check (`database`, `redis` or `storage`) failed, and the error details are in `make staging-logs SERVICE=app`. Once MySQL or Redis is back, the worker recovers without a restart.

An upload answers "file too large". That is a 413 from Caddy: the body is more than 2 MiB over the limit. Check `UPLOAD_MAX_BYTES`.

`docker compose exec app php -i` shows different limits. `exec` bypasses the entrypoint, so php.ini uses its defaults (11 and 12 MiB). To see the real values, run it through `/usr/local/bin/docker-entrypoint php -i`.

<!-- SYNC: stage-04 -->

No emails arrive. Check in this order: `make staging-logs SERVICE=queue-worker` (the consumer is running, no SMTP errors), `make staging-logs SERVICE=scheduler` (the relay publishes events), the RabbitMQ UI at http://127.0.0.1:15672 (messages in `notifications` and `notifications.failed`), and the value of `NOTIFICATION_EMAIL`.

<!-- /SYNC -->

<a id="limitations"></a>
## Known limitations and trade-offs

- There is no authentication (by the assignment): everyone who opens the address can reach every file.
- No antivirus scans uploaded content. Only the PDF and DOCX structure is checked. The DOCX limits rely on zip headers and nothing is unpacked. If a program ever opens these files, it needs limits of its own.
- The whole env file goes to every application container, so `scheduler` and `queue-worker` see its secrets too.
- An abandoned file (the process was killed between the disk write and the row insert) is never removed. An ordinary insert failure does clean the file up.
- Staging demo files live for 24 hours and are not recreated until the database volume is destroyed.
- The interface shows time in the browser's locale and time zone, while storage and the API use UTC.
- The rate limiter counts per IP. Behind a proxy the count is only correct with the right `TRUSTED_PROXIES`.
- All services run on one Compose host. The project adds no high availability for MySQL, Redis or RabbitMQ.
- Predis is written in PHP and a little slower than phpredis, but phpredis does not build on PHP 8.6.

<!-- SYNC: stage-03b -->

- Physical cleanup handles one batch per minute. If more than `CLEANUP_BATCH_SIZE` files expire per minute, the backlog of files to delete from disk grows, though logical expiration is not affected.

<!-- /SYNC -->

<!-- SYNC: stage-04 -->

- Notifications are delivered at-least-once, so a consumer failure can produce a repeated email. Notification delay is normally seconds (the relay interval is 10 seconds) and grows until the broker returns if it is unavailable. Events in `notifications.failed` are handled by hand.

<!-- /SYNC -->

<!-- SYNC: stage-08 -->

- The repository has no remote server, so the workflows were checked locally (`actionlint`, running the make targets) and have not yet run on GitHub Actions.

<!-- /SYNC -->

<!-- SYNC: stage-07 -->

- Rolling back the image does not roll back migrations. Schema compatibility between neighboring releases is the developer's job (expand and contract).
- Zero-downtime rollout depends on an external Traefik and on the `docker-rollout` plugin, which has to be installed on the server.

<!-- /SYNC -->
