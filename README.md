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
| PHPUnit, Paratest, Larastan, Pint | PHPUnit 13.5, Paratest 7.31, Larastan 3.16, Pint 1.32 | tests, static analysis (level 6), code style |

Why predis and not phpredis: the phpredis extension does not compile on PHP 8.6 (a build error in `redis_cluster.c`), so every env template sets `REDIS_CLIENT=predis`. Predis is written in PHP and is usually a little slower, which does not matter for this project.

The frontend uses Bootstrap and jQuery, with no Vue, React or Livewire. There are no CDNs: the application serves all of its own files.

<a id="architecture"></a>
## Architecture

All PHP services run from one image. FrankenPHP is the only HTTP server: it serves files from `public/` and passes everything else to an Octane worker. There is no Nginx or PHP-FPM.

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
    worker --> smtp["SMTP or Mailpit"]
```

Traefik is not part of the stack: it runs separately, and `app` only labels itself for it (see [Traefik integration](#traefik)).

<a id="services"></a>
## Docker services

| Service | Where | Responsibility |
|---|---|---|
| `app` | always | Octane on FrankenPHP: pages, JSON API, static files. Publishes hashed assets to a shared volume. The only service with `build:` |
| `scheduler` | always | `php artisan schedule:work`: runs `documents:cleanup` every minute and `outbox:relay` every 10 seconds |
| `queue-worker` | always | `rabbitmq:consume`, sends the emails |
| `rabbitmq` | always | the official `rabbitmq:4.4.1-management-alpine` image, data in a volume |
| `mysql` | `internal-dbs` profile | `mysql:9.7.4`, utf8mb4 / `utf8mb4_0900_ai_ci` |
| `redis` | `internal-dbs` profile | `redis:8.12.2-alpine`, AOF, password required |
| `init` | staging | one-shot: waits for MySQL, runs `migrate --force` and `StagingSeeder` |
| `mailpit` | staging | mail capture, web UI and API |
| `tests` | `tests` profile, staging | container for lint, analysis and tests (the `dev` target, no bind mount) |

`app`, `scheduler`, `queue-worker` and `init` run from one image. Only `app` has a `build:` section and the others use `${APP_IMAGE}:${IMAGE_TAG}`, so `docker compose build` builds it once. Containers run as the `app` user (UID 1000) with `cap_drop: ALL` and `no-new-privileges`. The MySQL, Redis and RabbitMQ ports are not published. In staging only the application, Mailpit and the RabbitMQ UI are exposed, all on `127.0.0.1`. The health checks of `scheduler` and `queue-worker` verify that the needed process is alive, and the `app` check calls `/health`.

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

One `documents:cleanup` run first handles one batch of rows that need another deletion attempt (`deleted_at IS NOT NULL AND purged_at IS NULL`), then takes expired files in batches of `CLEANUP_BATCH_SIZE` (100 by default) and keeps going until the expired files run out or the `CLEANUP_TIME_BUDGET_SECONDS` budget ends (45 seconds by default, shorter than the schedule interval). A budget of 0 gives one batch, and `--budget` overrides it for a manual run. Whatever did not fit into the budget waits for the next run.

<a id="notifications"></a>
## RabbitMQ notifications

The delete request knows nothing about RabbitMQ or SMTP. It only writes an event to the outbox, so an unavailable broker or mail server neither breaks deletion nor loses notifications.

```mermaid
sequenceDiagram
    autonumber
    participant C as Browser or the cleanup command
    participant A as app / DocumentDeletionService
    participant DB as MySQL
    participant R as outbox:relay (scheduler)
    participant Q as RabbitMQ, notifications queue
    participant W as queue-worker (rabbitmq:consume)
    participant M as Laravel Mail, Mailpit

    C->>A: DELETE /api/documents/:id or expiry
    A->>DB: transaction: claim the document and an outbox row
    A->>A: delete the file, set purged_at
    A-->>C: 204
    loop every 10 seconds
        R->>DB: select unpublished rows FOR UPDATE SKIP LOCKED
        R->>Q: persistent message (mandatory)
        Q-->>R: publisher confirm
        R->>DB: published_at
    end
    alt broker down, nack, return or no confirm
        R->>DB: attempts + 1, next_attempt_at by backoff, last_error
    end
    Q->>W: message
    W->>DB: event already handled? (notification_deliveries)
    W->>M: send the email
    W->>DB: record event_id
    W-->>Q: ack
    alt the job fails
        W-->>Q: retry after 10, 30, 60, 120 s
        Q->>Q: after 5 attempts into notifications.failed, a row in failed_jobs
    end
```

How an event travels from deletion to the email:

1. The event lands in `document_deletion_events` in the same transaction as the deletion mark. Either both records exist or neither does.
2. The scheduler runs `outbox:relay` every 10 seconds. In one transaction it takes the due rows (`FOR UPDATE SKIP LOCKED`, at most `OUTBOX_BATCH_SIZE`), publishes each as a `SendDocumentDeletedNotification` job to the `notifications` queue and sets `published_at`. When no row is due, it does not touch the broker.
3. Publisher confirms come from the `App\Queue\ConfirmingRabbitMQQueue` class: it puts the channel into confirm mode and publishes with the `mandatory` flag. A `nack`, a returned unroutable message and a missing confirm within `RABBITMQ_CONFIRM_TIMEOUT` (5 seconds) all count as a failed publish. Delayed retries go through the same path.
4. When a publish fails, the batch stops at that row. Its `attempts` grows, and `next_attempt_at` moves by 5, 10, 20, 40, 80, 160 seconds and then by 300. The reason goes into `last_error`, and an `outbox.publish_failed` error goes to the log. The remaining rows wait for the next run. An event is never dropped, however many attempts it takes.
5. `php artisan messaging:setup` creates the queues: durable `notifications.failed` and durable `notifications`, whose dead-letter target is `notifications.failed`. `queue-worker` runs the command before it starts, and the relay ensures the topology before its first publish. The queues are classic, not quorum: there is one broker, so replication would give nothing, and the retry and dead-letter design relies on dead-lettering. Messages are persistent.
6. `queue-worker` runs `php artisan messaging:setup && exec php artisan rabbitmq:consume rabbitmq --queue=notifications --tries=5 --timeout=60 --max-time=3600 --sleep=1 --prefetch-count=1`. `--prefetch-count=1` keeps at most one unacknowledged message in the worker. Once an hour `--max-time` ends the process, Compose restarts it, and that bounds memory growth. On SIGTERM the worker finishes its current job, acknowledges it and exits with code 0.
7. The job looks up `event_id` in `notification_deliveries`, sends the email through Laravel Mail (SMTP, timeout `MAIL_TIMEOUT`, 20 seconds by default) and records `event_id`. An event that was already handled is skipped and acknowledged.
8. `SendDocumentDeletedNotification` makes up to 5 attempts with pauses of 10, 30, 60 and 120 seconds. After the fifth failure the message goes to `notifications.failed`, a row appears in `failed_jobs`, and the log gets a `notifications.failed` error with the event and document ids. A job that does not finish within 45 seconds fails at once and gets no retries, and the container restarts afterwards. An event with an unknown schema or without `event_id` is dead-lettered immediately, because retrying cannot repair it. An empty or invalid `NOTIFICATION_EMAIL` gives an explicit error and the same retries.

What is guaranteed:

- From the outbox to the broker, delivery is at least once. `published_at` is set after the broker confirms. If the relay dies between the confirm and the commit, the row is published again, and the consumer drops the duplicate by `event_id`.
- From the broker to the email, it is also at least once. The message is acknowledged after the job returns, and the email is handed to SMTP before `event_id` is recorded. A crash between those steps, or two consumers taking the same duplicate at the same moment, can send the email twice. The system does not promise exactly one email.
- Order is not guaranteed after retries, and it is not needed here.
- The broker is down: uploads and deletes answer as usual, `/health` stays `ok` (RabbitMQ is not part of it), and events wait in the outbox and go out when the broker returns. Checked on staging: with RabbitMQ stopped, `DELETE` answered 204 in 31 ms, the relay logged `outbox.publish_failed` with a growing pause, and after the broker started again the email arrived.
- The mail server is down: the job is retried on the schedule from item 8, then lands in `notifications.failed`.

Checked on staging: the relay ticks every 10 seconds, including across the minute change; emails for a manual and an automatic deletion reached Mailpit in the same second; with `NOTIFICATION_EMAIL=not-an-address` in a real worker the attempts came at +10, +30, +60 and +120 seconds, and after the fifth the message was in `notifications.failed` with a row in `failed_jobs`. SIGTERM during a job lets the job finish and acknowledges it, and SIGKILL puts the message back in the queue.

Parameters: `RABBITMQ_QUEUE`, `RABBITMQ_CONFIRM_TIMEOUT`, `RABBITMQ_HEARTBEAT`, `OUTBOX_BATCH_SIZE`, and also `RABBITMQ_CONNECTION_TIMEOUT` and `MAIL_TIMEOUT` (they are not in `.env.example`).

Known limitation. The `laravel-queue-rabbitmq` 15.0.2 library does not work with Laravel 13.46: its own consumer loop dies on the first message with `ArgumentCountError`, because Laravel 13 changed the Worker API and there is no newer library version. The consumer therefore runs `App\Queue\RabbitMQConsumer`, the same loop on the current API. The class replaces the `rabbitmq.consumer` binding in `AppServiceProvider`, and it should be deleted when the library catches up with Laravel.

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

Production runs from the image published to GHCR, behind an already running external Traefik. There is no need to build the image on the server.

What you need: Docker with Compose v2, bash, GNU make, the [`docker-rollout`](https://github.com/wowu/docker-rollout) plugin v0.14, an external Traefik with the Docker provider and a shared network, and MySQL and Redis (external, or the `internal-dbs` profile).

```bash
cp .env.example .env
# fill in the CHANGE_ME values: passwords, APP_URL, SMTP, NOTIFICATION_EMAIL, TRAEFIK_*
# APP_IMAGE=ghcr.io/monikon22/documents-safe-service-app
# IMAGE_TAG=sha-<full commit SHA> or a release number without v, for example 1.2.3
make install-rollout
make production
```

In `.env.example`, `APP_IMAGE` is `ghcr.io/OWNER/documents-safe-service-app`: replace `OWNER` with the repository owner (`monikon22` for this repository). CI publishes the image as `ghcr.io/<owner>/<repo>-app`.

`make install-rollout` downloads `docker-rollout` v0.14 from the pinned address and checks its SHA-256, and running it again changes nothing. `make production` fills an empty `APP_KEY` (an existing one is never overwritten) and runs `scripts/deploy.sh`. The first start takes the same path as a normal rollout: `docker rollout` simply starts the service when no containers exist yet. The script pulls the image, checks its labels, starts the infrastructure, runs migrations once and starts the application (the steps are described in [Updating and rolling back images](#updating)). To run migrations by hand, use `make production-migrate`; the seeder never runs in production. The production `app` service publishes no ports and has no fixed `container_name`, which `docker rollout` requires.

Pin the image with an immutable tag, not `latest`: the script rejects `latest`. Check the state with `make production-status` and `make production-logs SERVICE=app`.

<a id="make-targets"></a>
## Make targets

`make help` prints the list with descriptions. Variables you can override: `STAGING_ENV_FILE`, `PROD_ENV_FILE`, `STAGING_PROJECT`, `PROD_PROJECT`, `IMAGE_TAG`, `TAG`, `TEST_IMAGE`, `TEST_PROCESSES`, `E2E_SCOPE`, `LOG_DIR` and `SERVICE` (for logs). Example: `make staging-logs SERVICE=queue-worker`.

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
| `make staging-verify` | checks migrations, seed rows and readiness of the running stack |
| `make staging-collect-logs` | writes service logs to `LOG_DIR` (`staging-logs` by default), replacing secret values with `***` |
| `make install-rollout` | installs the pinned version of the `docker-rollout` plugin (verifies SHA-256) |
| `make production-key` | fills an empty `APP_KEY` in the production env file, never touches an existing one |
| `make production` | first start: checks, image, infrastructure, migrations, application |
| `make production-deploy TAG=<tag>` | zero-downtime release of a new version (`docker rollout`) |
| `make production-rollback TAG=<tag>` | rolls back to a published tag, does not roll the database back |
| `make production-pull` | pulls the application image from GHCR |
| `make production-stop` | stops and removes production containers, volumes stay |
| `make production-logs` | container logs |
| `make production-status` | service status |
| `make production-migrate` | migrations in production (never seeders) |
| `make smoke-rollout` | rollout smoke test under continuous traffic with a local Traefik (on demand, not in CI) |
| `make test-image` | builds the test image (the `dev` target) |
| `make test-unit` | unit tests |
| `make test-integration` | Feature and Integration tests against MySQL, in parallel |
| `make test-e2e` | the full Playwright suite on staging (no specs yet) |
| `make test-e2e-affected` | only the specs affected by the changes (see [affected E2E test selection](#e2e-affected)) |
| `make test` | image, unit, integration and the full E2E suite |
| `make lint` | `pint --test` |
| `make analyse` | PHPStan (Larastan) |
| `make audit` | `composer audit` and `npm audit` (needs network) |
| `make ci` | local CI: lint, analyse, unit, integration, affected E2E (`E2E_SCOPE=full` for all) |

Complex logic lives in `scripts/*.sh`: they exit with clear codes, need no input and print no secrets.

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
| `APP_IMAGE` | `ghcr.io/OWNER/documents-safe-service-app` | image name (staging: `documents-safe-app`) |
| `IMAGE_TAG` | `CHANGE_ME` | image tag (staging: `staging`) |

Laravel and Octane:

| Variable | Default | Purpose |
|---|---|---|
| `APP_NAME`, `APP_URL` | `Documents Safe`, `https://documents.example.com` | name and public address |
| `APP_ENV`, `APP_DEBUG` | `production`, `false` | environment and debug mode |
| `APP_KEY` | empty | encryption key, generated by `scripts/ensure-app-key.sh` |
| `APP_TIMEZONE` | `UTC` | application time zone |
| `LOG_CHANNEL`, `LOG_LEVEL` | `stderr`, `info` | JSON logs on stderr |
| `TRUSTED_PROXIES` | RFC 1918 private ranges | CIDRs of proxies whose `X-Forwarded-*` headers are trusted; in production narrow it to the Traefik network subnet |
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
| `CLEANUP_TIME_BUDGET_SECONDS` | `45` | how many seconds one cleanup run keeps processing batches |
| `OUTBOX_BATCH_SIZE` | `100` | outbox publishing batch size |
| `UPLOAD_RATE_LIMIT_PER_MINUTE` | `30` | uploads per minute per IP |
| `DELETE_RATE_LIMIT_PER_MINUTE` | `60` | deletions (`DELETE /api/documents/{id}`) per minute per IP, `429` above the limit |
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
| `SESSION_SECURE_COOKIE` | `true` (staging `false`) | the session cookie is sent over HTTPS only; `false` is needed only for the plain-HTTP Traefik mode, otherwise the browser drops the cookie and the CSRF check fails |

RabbitMQ and email:

| Variable | Default | Purpose |
|---|---|---|
| `QUEUE_CONNECTION` | `rabbitmq` | queue connection |
| `RABBITMQ_HOST`, `RABBITMQ_PORT` | `rabbitmq`, `5672` | broker |
| `RABBITMQ_USER`, `RABBITMQ_PASSWORD` | `documents`, `CHANGE_ME` | account |
| `RABBITMQ_VHOST`, `RABBITMQ_QUEUE` | `/`, `notifications` | vhost and queue |
| `RABBITMQ_HEARTBEAT`, `RABBITMQ_CONFIRM_TIMEOUT` | `30`, `5` | heartbeat and publisher confirm wait, seconds |
| `RABBITMQ_CONNECTION_TIMEOUT`, `MAIL_TIMEOUT` | `3`, `20` | broker connection timeout and SMTP timeout, seconds (not in `.env.example`) |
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
| `TRAEFIK_ENTRYPOINTS` | `websecure` | entrypoints (`web` for plain HTTP) |
| `TRAEFIK_TLS_ENABLED` | `true` | HTTPS; `false` means plain HTTP and needs `SESSION_SECURE_COOKIE=false` with an `http://` `APP_URL` |
| `TRAEFIK_CERT_RESOLVER` | empty | ACME resolver; empty means a certificate Traefik already has |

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

To check the whole chain, clear the mailbox (`curl -s -X DELETE http://127.0.0.1:8025/api/v1/messages`), delete a file with the button on http://127.0.0.1:8080/documents and look at the messages (`curl -s http://127.0.0.1:8025/api/v1/messages`).

The email arrives within a few seconds, because the relay runs every 10 seconds. Right after the stack starts, the scheduler can stay silent for up to a minute. The subject is `Document deleted: <file name>`, and the body has the file name, the reason (`Deleted manually` or `Expired: the retention period ended and the document was removed automatically`), the upload and deletion times in UTC, the document id and the event id. To expire a file without waiting a day, use the staging service endpoints: `POST /_testing/documents/<id>/expire` and `POST /_testing/cleanup`. If RabbitMQ was stopped, the email arrives after it starts again.

<a id="traefik"></a>
## Traefik integration

The application is designed to run behind an existing external Traefik. The Docker provider labels sit on the `app` service only, and Traefik goes straight to FrankenPHP on port 8000: there is no other web server in the stack. Everything is configured with `TRAEFIK_ENABLED`, `TRAEFIK_ROUTER_NAME`, `TRAEFIK_DOMAIN`, `TRAEFIK_NETWORK`, `TRAEFIK_ENTRYPOINTS`, `TRAEFIK_TLS_ENABLED` and `TRAEFIK_CERT_RESOLVER`.

Compose has no conditional interpolation, so the labels live in separate override files, and `scripts/compose.sh` adds the ones the env file asks for (production only): `docker-compose.traefik.yml` (router and service labels, the external network `TRAEFIK_NETWORK`), `docker-compose.traefik-tls.yml` (`tls=true`) and `docker-compose.traefik-acme.yml` (`tls.certresolver`). The table in [TLS setup](#tls) shows which files are used in which mode. With `TRAEFIK_ENABLED=false` (the default) no external network is needed, so staging and local runs work without Traefik. `bash scripts/compose.sh production --preflight` checks the configuration, the external network and the selected mode.

What matters behind a proxy:

- The production `app` publishes no ports, and traffic comes only through Traefik on the `TRAEFIK_NETWORK` network.
- Laravel trusts `X-Forwarded-*` only from addresses in `TRUSTED_PROXIES`. By default that is all RFC 1918 private ranges. In production narrow the value to the CIDR of the Traefik network (`docker network inspect <TRAEFIK_NETWORK>` shows it), so that a foreign container on a neighbouring network cannot forge the headers.
- Caddy adds `Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'` to every response. Scripts, styles and requests are allowed from the own origin only, and `data:` is open for images because the Bootstrap icons are data URIs in its CSS. For that reason the page Blade templates have no inline `<script>`, `<style>` or `style=` attributes: styles live in `resources/css/app.css`, and the JS sets the width of the upload bar through jQuery `.css()`, which the policy allows. The header is configured in `docker/app/Caddyfile`.
- The Traefik Docker provider sends no traffic to a container until its health check is `healthy`, and drops the container from rotation as soon as its status stops being `healthy`. The `app` health check calls `/health` and fails when the file `/tmp/drain` exists in the container. The removal of the old container during a rollout is built on this. Do not set `providers.docker.allowEmptyServices` expecting unhealthy containers to stay in rotation, and do not turn off `providers.docker.watch`.

Nginx. It is not in the stack, and that is the project owner's choice. FrankenPHP is built on Caddy, so Caddy serves static files itself: a request for JS or CSS never reaches PHP and does not occupy Octane workers. Nginx between Traefik and the application would add one more proxy on the request path and one more image to build and roll out together with the application. Nobody forbids whoever deploys the application to use Nginx or Apache. The project owner's advice is to run Traefik as a separate docker compose project and, if an external Nginx or Apache already runs on the server, to forward the Traefik port to it. Traefik will route the traffic to the right application container on its own.

<a id="tls"></a>
## TLS configuration

TLS terminates at Traefik. Inside, FrankenPHP listens on plain HTTP on port 8000 and requests no certificates (`auto_https off`). The mode is chosen by variables in the env file, and `scripts/compose.sh` adds the matching override files. Three modes are supported:

| Mode | Variables | Files added to `docker-compose.yml` |
|---|---|---|
| HTTP without TLS | `TRAEFIK_ENABLED=true`, `TRAEFIK_TLS_ENABLED=false`, `TRAEFIK_CERT_RESOLVER` empty | `docker-compose.traefik.yml` |
| HTTPS with an existing certificate | `TRAEFIK_TLS_ENABLED=true`, `TRAEFIK_ENTRYPOINTS=websecure`, `TRAEFIK_CERT_RESOLVER` empty | `docker-compose.traefik.yml`, `docker-compose.traefik-tls.yml` |
| HTTPS with an automatic certificate (ACME) | `TRAEFIK_TLS_ENABLED=true`, `TRAEFIK_ENTRYPOINTS=websecure`, `TRAEFIK_CERT_RESOLVER=<resolver name from the Traefik configuration>` | `docker-compose.traefik.yml`, `docker-compose.traefik-tls.yml`, `docker-compose.traefik-acme.yml` |

The resolver label is added only in ACME mode. The defaults in `.env.example` describe the first HTTPS mode: `OCTANE_HTTPS=true`, `APP_URL=https://…` and `SESSION_SECURE_COOKIE=true` go together with `TRAEFIK_TLS_ENABLED=true`. For plain HTTP set `TRAEFIK_TLS_ENABLED=false`, `TRAEFIK_ENTRYPOINTS=web`, `OCTANE_HTTPS=false`, `SESSION_SECURE_COOKIE=false` and an `http://` `APP_URL`, otherwise the browser drops the Secure cookie and every POST/DELETE fails with 419. `compose.sh --preflight` rejects both inconsistent combinations: TLS off with a Secure cookie, and TLS on with an `http://` `APP_URL`. A resolver without `TRAEFIK_TLS_ENABLED=true`, or a `TRAEFIK_*_ENABLED` value other than `true` or `false`, is not ignored: the script stops with a message.

What was verified: `bash scripts/compose.sh production --preflight` builds the configuration in every mode (Traefik off, HTTP, TLS, ACME, each with and without the `internal-dbs` profile), and in ACME mode the labels merge into the expected set. What was not verified: issuing a certificate and TLS routing on a real Traefik with ACME. The smoke test of the rollout confirms operation behind Traefik in HTTP mode (see [Updating and rolling back images](#updating)).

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
make test-e2e           # the full Playwright suite on staging
make test-e2e-affected  # only the affected specs
make test               # build the image once, then unit, integration and the full E2E suite
make ci                 # build the image once, then lint, analyse, unit, integration and the affected E2E specs
```

The aggregate targets (`test`, `ci`) build the test image once and pass `SKIP_BUILD=1` to the steps. Run them without `-j`, because the image has to exist before the first step. The image name is set by `TEST_IMAGE` (`documents-safe-dev:local` by default). `make test` and `make ci` leave the staging stack running, like `make staging`. `E2E_SCOPE=full make ci` runs the full E2E suite instead of the affected specs.

Always run the tests through `make`: the targets build the image and connect MySQL, Redis and RabbitMQ. A bare `php artisan test` would fall back to the SQLite settings in `phpunit.xml`, while the project is built for MySQL.

The tests never touch staging data. They use the `documents_test` database (created by `docker/mysql/init/01-test-database.sql` when the MySQL volume is first initialized) and Redis database 15, keep cache and sessions in memory, and run the queue synchronously. Tests that need the broker or Redis use the real services of the stack.

Parallel runs. Feature and Integration go through `php artisan test --parallel --processes=${TEST_PROCESSES:-2}` on paratest 7.31 and PHPUnit 13.5, and Unit stays serial. Each process works in its own database, `documents_test_test_N` (the grant on `documents_test%` comes from `docker/mysql/init/01-test-database.sql`). The default is two processes, not the number of cores: each one boots the application and runs `migrate:fresh` in its own database, and MySQL runs that DDL one statement at a time. Change it with a variable: `TEST_PROCESSES=4 make test-integration`, and `1` means serial. Tests-only timings on 16 cores: 2 processes 2.5–2.8 s, 3 processes 3.1–3.3 s, 4 processes 3.3–3.8 s, serial 3.5 s, 8 processes 11.6–12.0 s, 16 processes 7.8–9.7 s. Today the gain is about a second on 92 tests and grows with the suite. The deletion race test used to wait 4 seconds per scenario, and now its child processes start on a signal, which cut the suites from 17 to about 5 seconds.

Timings in seconds (WSL on Docker Desktop, 16 cores, noisy numbers, not every cell was re-measured; taken before the E2E step was added to `make ci`):

| Target | Before, warm cache | After, warm cache |
|---|---|---|
| `make lint` | 8.9 | 7.2 (2.9 with the image reused) |
| `make analyse` | 14.3 | 11.3 (6.5 with the image reused) |
| `make test-unit` | 10.0 | 7.6 (2.6 with the image reused) |
| `make test-integration` | 28.4 | about 10 |
| `make ci` | 65.1 (cold 101.9) | 42.2 |

Details and explanations: [`decisions/STAGE_03B_DECISIONS.md`](decisions/STAGE_03B_DECISIONS.md). How to write tests that are safe to run in parallel is described in [`AGENTS.md`](AGENTS.md): a database per process number, suffixes for shared resources, no fixed `sleep` calls.

The Playwright E2E scaffold is ready, but the repository has no E2E specs yet. The `tests/e2e/specs/` directory is empty: the project owner decided to ship the first version without specs and to write them in the last stage. The project therefore has no E2E coverage today. What is already in place:

- `playwright.config.ts`: projects `chromium`, `firefox`, `webkit` and `mobile-chromium` (Pixel 7), 60 seconds per test, two retries only when `CI` is set, reports in `playwright-report/` and `test-results/junit.xml`;
- the runner image `tests/e2e/Dockerfile` on `mcr.microsoft.com/playwright:v1.66.0-noble` and the `e2e` service in `docker-compose.test.yml`;
- typed helpers in `tests/e2e/support/`: a client for the documents API, the `/_testing/*` endpoints, a Mailpit client that waits for a message by condition, and a shared `test` with fixtures;
- `make test-e2e` (starts staging, waits for the scheduler's first tick, type-checks, runs Playwright with `--pass-with-no-tests`, copies the reports) and `make test-e2e-affected`.

For now a run with zero specs only proves that the stack starts, the helpers compile and the reports are created. The helpers were exercised by a throwaway spec that never reached the repository: upload, list, delete, expiry and an email in Mailpit through the real outbox, RabbitMQ and consumer passed in all four projects. The planned scenarios are described in `decisions/IMPLEMENTATION_PLAN.md`.

<a id="e2e-affected"></a>
## Affected E2E test selection

On push, only the E2E specs a change could affect are run, not all of them. The choice is made by `scripts/e2e-affected.mjs` (Node 24+, no npm packages) from the map in `tests/e2e/affected-map.json`.

Why a map and not `--only-changed` alone: Playwright builds its import graph from TypeScript only, so a change to a controller, a migration or a Blade template is invisible to it. The knowledge about PHP and the frontend therefore lives in the map, and `--only-changed` applies only to E2E code outside `tests/e2e/support/**` and `tests/e2e/specs/**`. In practice it is almost never used: the runner image has no `.git`, and without history the selector replaces such a request with the full suite. The map covers backend changes, and anything it cannot classify leads to a full run.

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

While the repository has no spec files, any selection that includes at least one spec ends in `full`, because the selector treats a missing spec as drift in the map. A documentation-only change gives `none`. The selector's own tests:

```bash
docker run --rm -v "$PWD:/app" -w /app node:26.15.0-alpine \
  sh -c 'apk add --no-cache git >/dev/null && git config --global --add safe.directory "*" && node --test scripts/tests/'
```

<a id="ci"></a>
## CI/CD

The `.github/workflows/ci.yml` workflow runs in four cases:

- a push to `main` and to `v*` tags;
- `pull_request`;
- every night at 02:00 UTC (`0 2 * * *`);
- manually (`workflow_dispatch`): you choose the E2E scope (`full` or `affected`) and the browsers (`chromium,firefox,webkit` by default).

Pushes trigger a run for `main` and `v*` tags only; feature branches are checked through pull requests. A branch without an open pull request gets no run of its own: otherwise a branch with a PR would run twice. Default permissions are `contents: read`. Every action is pinned to a commit SHA.

```text
quality, unit, integration, assets, build   start together
build   --> staging-e2e                      image from build, staging stack, E2E
build   --> security                         nightly and manual runs only
all others except security --> publish       push to main and v* tags only
```

| Job | What it does |
|---|---|
| `quality` | `make lint`, `make analyse` |
| `unit` | `make test-unit` |
| `integration` | `make test-integration`, then `make staging-destroy` |
| `assets` | `npm ci`, `npm run build`, a check of `public/build/manifest.json`, `npm run typecheck` |
| `build` | builds the `app` image once and saves it as the `app-image` artifact (kept for 1 day) |
| `staging-e2e` | loads the artifact, checks the id and the `revision` label, starts staging from that image (`make staging`), runs `make staging-verify`, then E2E, and always `make staging-collect-logs` and `make staging-destroy` |
| `security` | `make audit` (composer audit and npm audit) and a Trivy scan of the image (HIGH and CRITICAL only, vulnerabilities without a fix are ignored) |
| `publish` | pushes the same image to GHCR (see [Publishing to GHCR](#ghcr)) |

The image is built once, tested and published unchanged: only the artifact moves between jobs, and nothing reaches the registry before the tests are green. `make staging-verify` checks that `app`, `scheduler`, `queue-worker` and `init` run exactly the loaded image. The jobs call the same make targets as local work, so `make ci` repeats the pipeline on a developer machine. Staging in CI is the same as local staging and differs only by `STAGING_NO_BUILD=1`.

On a push or a pull request, E2E runs in Chromium and picks only the affected specs (`make test-e2e-affected`; the comparison base is `origin/<base>` for a PR and `github.event.before` for a push). The nightly run and a manual `full` run use the full suite: Chromium, Firefox and WebKit by default. There are no specs yet, so the E2E step passes with zero tests: the time goes into building the runner image, starting the stack and waiting for the scheduler (up to a minute).

The nightly run adds the `security` job: `composer audit`, `npm audit` and a Trivy scan of the image. It is not part of the `publish` conditions: a new advisory can turn the nightly run red without any change in the code, and an unrelated release should not be blocked by that.

Cancellation is configured per job: a new push or a PR update cancels the tests of the previous run, but not `publish` (it has its own group that never cancels), and nightly and manual runs are never cancelled.

The first run on GitHub (run 48836492350) failed at `make staging`: Compose 2.38.2 on the runner answers `has no healthcheck configured` for services that have no health check in the Compose file. The fix was process-based health checks on `scheduler` and `queue-worker`. The next run (run 48840754920, commit `dae7396`) passed completely and the image was published. The `security` job is skipped in it: it runs only nightly and manually.

When CI does not run. A change that touches only `README*.md`, `decisions/**`, `docs/**`, `AGENTS.md` and `CLAUDE.md` starts no `push` or `pull_request` run (`paths-ignore`). If a push contains even one file outside the list, the pipeline runs. Nightly and manual runs ignore path filters. GitHub does not evaluate path filters for tags, so a `v*` tag always starts CI; this has not been tried in practice because there are no tags yet.

The second way is `[skip ci]` at the end of a commit subject (`docs(readme): fix typo [skip ci]`). GitHub also accepts `[ci skip]`, `[no ci]`, `[skip actions]` and `[actions skip]`. For a push of several commits the last one counts, so put the marker in the last commit. For a pull request the HEAD commit counts. Use the marker for changes that `paths-ignore` does not know about (for example a comment in a script), and never for code, configuration, dependencies, the Dockerfile or workflows: those need the tests and the image build. The rule is written down in [`AGENTS.md`](AGENTS.md).

What follows from this:

- A skipped run leaves the required checks in the Pending state. If branch protection for `main` is enabled and requires the CI jobs, a documentation-only pull request cannot be merged. The ways out: do not require CI for documentation, push documentation straight to `main`, or add an always-running workflow with the same job names. There is no branch protection yet, and a stand-in green check was not added in advance.
- A skipped push builds and publishes no image, so a documentation commit has no `sha-<commit>` tag. Deploy a release tag or the SHA of the last commit that went through CI.
- The nightly run watches `main` regardless of skips: if `[skip ci]` ends up by mistake on a commit on top of broken code, the next night finds it.

<a id="ghcr"></a>
## GHCR publication

One custom image is published: `ghcr.io/<owner>/<repository>-app`, which for this repository is `ghcr.io/monikon22/documents-safe-service-app` (lower case). MySQL, Redis, RabbitMQ and Mailpit come from official images and are not republished.

The image is built once (the `build` job), tested in `staging-e2e` and pushed to the registry without a rebuild: `publish` loads the same tar archive, checks the image id and runs `docker tag` and `docker push`. Publishing happens only on a push to `main` and on `v*` tags, and only when all the other jobs finished green. Pull requests, scheduled runs and manual runs do not publish: a rebuild of the same commit is not byte-identical to the first build and would give the `sha-<commit>` tag a second digest.

| Tag | When |
|---|---|
| `sha-<full commit SHA>` | always, an existing tag is never overwritten |
| branch name | a push to a branch (`main`) |
| `1.2.3` (no `v`) | a push of tag `v1.2.3` |
| `latest` | the default branch only |

Image labels: `org.opencontainers.image.revision` is the full SHA, and `org.opencontainers.image.version` is `sha-<SHA>` or the release number. `make production-deploy` uses them to check that the pulled tag matches the requested release. Only the `publish` job has the `packages: write` permission, and pull requests have no access to the registry. The image carries no provenance or SBOM: it is pushed from a tar archive, not from buildx.

Checked after the first green run: `ghcr.io/monikon22/documents-safe-service-app:latest` can be pulled without authentication, and its `revision` and `version` labels point to commit `dae7396` (`sha-dae7396ed5aaae4d2614afd92f48022a5d76b073`).

<a id="retention"></a>
## Image retention policy

A separate workflow, `.github/workflows/ghcr-retention.yml` (the logic is in `scripts/ghcr-retention.mjs`), cleans up old package versions. It runs on Sundays at 03:17 UTC and on demand. By default it only logs what it would delete. Why a custom planner was written instead of a ready-made action is explained in [`decisions/STAGE_08A_DECISIONS.md`](decisions/STAGE_08A_DECISIONS.md).

| Version | Rule |
|---|---|
| tag `latest`, stable semver (`vX.Y.Z`, `X.Y.Z`) | always kept |
| a tag matching `protected_tags_regex` (`prod`, `production`, `release`, `rollback`, `deploy` and variants) | always kept |
| untagged | deleted when older than 30 days |
| temporary tags (`pr-*`, `tmp-*`, `cache-*` and similar) | deleted when older than 30 days |
| other tags (SHA, branches, pre-releases) | the 10 newest are kept, the rest are deleted only if they are also older than 30 days |
| a version referenced by a kept one | kept |

Multi-platform manifests and attestations (provenance, SBOM) are protected: the script reads the manifests of kept versions and does not touch the versions they reference. If any manifest cannot be read, the run stops before the first deletion.

Workflow parameters: `dry_run` (`true` by default), `keep_recent`, `untagged_max_age_days` and `protected_tags_regex`. For scheduled runs the repository variables `GHCR_RETENTION_KEEP_RECENT`, `GHCR_RETENTION_UNTAGGED_MAX_AGE_DAYS`, `GHCR_RETENTION_PROTECTED_TAGS_REGEX` and `GHCR_RETENTION_TEMPORARY_TAGS_REGEX` take their place. Scheduled runs stay in dry-run mode until the variable `GHCR_RETENTION_DRY_RUN` equals `false`, so nothing is deleted before that. Once it is enabled, `sha-*` tags beyond the newest `keep_recent` are not protected unless they match `protected_tags_regex`. Mark the images of releases you may roll back to with a protected tag in advance (for example `release-1.2.3` or `rollback-1.2.3`), otherwise they will be removed after 30 days.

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

Production is updated with:

```bash
make production-deploy TAG=<tag-or-SHA>
```

Use a tag that exists in the registry: `sha-<full commit SHA>` or a release number without `v` (for example `1.2.3`). A branch tag and `latest` do not qualify, because they are not releases. A tag is required: `TAG` or `IMAGE_TAG`. An image for a commit that CI skipped (for example one with documentation changes only) is not in the registry, and `deploy.sh` exits with code 5 for that SHA.

`scripts/deploy.sh` runs the steps in order and stops at the first error:

1. validates the env file, the Traefik override selection and `compose config`;
2. takes a lock (`flock`), so two rollouts cannot run at once;
3. checks that `docker-rollout` is installed in the pinned version;
4. pulls the image from GHCR;
5. compares the `org.opencontainers.image.version` and `revision` labels with the requested release;
6. starts the missing infrastructure (`rabbitmq`, plus `mysql` and `redis` with the `internal-dbs` profile) without recreating what already runs;
7. runs migrations once in a one-off container from the new image. The old version keeps serving meanwhile;
8. rolls out `app` through `docker rollout`;
9. recreates `scheduler` and `queue-worker`: Compose stops the old container before it creates the new one, so two schedulers never run together, and the worker finishes its current job or the broker redelivers it;
10. verifies readiness (two clean passes in a row: every container is running and healthy, the three PHP services run exactly the expected image, `/health` answers inside every `app`) and records the release in `.deploy/`.

MySQL, Redis and RabbitMQ are not restarted by a normal rollout. Exit codes: `5` the image could not be pulled, `6` the labels do not match the release, `8` migrations failed (nothing was rolled out), `9` the rollout failed (the old containers keep serving, the new ones are removed), `11` the readiness check failed after the rollout (the new release stays, and the message points to `make production-rollback`). The full list is in the header of `scripts/deploy.sh`.

How the zero-downtime rollout works. `docker rollout` starts twice as many `app` containers from the new image and waits until the new ones are healthy. If that does not happen within `ROLLOUT_TIMEOUT` (120 seconds), the new containers are removed and the old ones are untouched. Then the script pauses so Traefik learns about the new containers, and runs a pre-stop hook in every old one: `touch /tmp/drain && sleep N`. The `app` health check (every 5 seconds, 3-second timeout, three retries) fails while `/tmp/drain` exists, the container turns unhealthy, and Traefik stops sending it traffic. Only then does `docker rollout` stop it: SIGTERM, then the 25-second Caddy grace period (`stop_grace_period` is 35 seconds). The pause `N` is derived from the old container's health check settings (interval × retries + timeout + a 10-second margin) and defaults to 28 seconds; `DRAIN_SECONDS` overrides it. Requests already in flight continue during the pause and the stop, so an upload is not cut off. Assets work the same way: the new containers publish their hashed files into the shared volume before they become healthy, so a page from either version finds its files in either container.

Rollback:

```bash
make production-rollback TAG=<tag-or-SHA>
```

The command pulls the immutable image, verifies its labels, rolls it out the same way and writes `action=rollback` to `.deploy/releases.log`. It does not roll the database back. A rollback works when every migration since the target release was backward compatible. For that, make schema changes in the expand and contract style: first add nullable columns or new tables, then deploy code that writes to both places, and drop or rename only in a later release, once no running version reads the old shape. If a release dropped or renamed a column or table that the older code uses, changed a type or constraint that the older code violates, or moved data in a way the older code misreads, restore the schema by hand from a backup or ship a corrective forward migration, and only then roll the image back. Destructive migrations are not part of a routine rollout.

What was verified. `make smoke-rollout` (about 10 minutes, only Docker is needed; run by hand, no workflow calls it) builds two images: B differs from A by one CSS rule, so its stylesheet hash is different. It starts a local Traefik `traefik:v3.8.2` on `127.0.0.1:18081` and a separate Compose project, and during the rollout it runs four concurrent traffic loops: pages, assets named by freshly fetched HTML, fast uploads of `sample.pdf`, and slow uploads (about 13 seconds in flight, so one spans the moment of the switch). The result of one run:

| Scenario | Requests | Failures | Other |
|---|---|---|---|
| rollout from A to B | 3200 | 0 (no 502, 503 or 504) | 268 of 268 uploads returned 201, 10 slow ones were in flight during the rollout; every file stayed in the list; the rollout took 115 seconds |
| an image that never becomes healthy | 2390 | 0 | `deploy.sh` exited with code 9 after 82 seconds, the `app` container stayed the same, the broken one was removed, `scheduler` and `queue-worker` were untouched, the release record did not change |

Together that is about 5600 requests with no failures. The test confirmed on `traefik:v3.8.2` that a new container gets no traffic while it is `starting`, and that a drained old one causes no 502 or 503.

Not verified: TLS and ACME on a real Traefik, pulling the image from the registry inside `deploy.sh` (the smoke test runs with `SKIP_PULL=1`), the whole `rollback.sh` (it takes the same path as `deploy.sh --rollback`), and external MySQL and Redis. Everything else rests on one run on Docker Desktop, WSL, one host.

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

No emails arrive. Check in this order:

1. `make staging-logs SERVICE=queue-worker`: the consumer is running and the log has no SMTP errors. If the container keeps restarting and `messaging:setup` complains about incompatible arguments of the `notifications` queue, that queue was created by an older version without a dead-letter setting. Delete it (`rabbitmqctl delete_queue notifications` inside the `rabbitmq` container, the queue must be empty) or recreate the stack with `make staging-destroy`.
2. `make staging-logs SERVICE=scheduler`: the relay runs every 10 seconds. If the broker is down, you will see `outbox.publish_failed` lines with `attempts` and `next_attempt_at`. Right after the stack starts, the scheduler can stay silent for up to a minute.
3. The RabbitMQ UI at http://127.0.0.1:15672: messages in `notifications` and `notifications.failed`. An event in `notifications.failed` means five delivery attempts failed. The reason is in the `queue-worker` log (the `notifications.failed` error) and in the `failed_jobs` table.
4. The value of `NOTIFICATION_EMAIL`: an empty or invalid address leads to the same chain of retries and the dead-letter queue.

<a id="limitations"></a>
## Known limitations and trade-offs

- There is no authentication (by the assignment): everyone who opens the address can reach every file.
- No antivirus scans uploaded content. Only the PDF and DOCX structure is checked. The DOCX limits rely on zip headers and nothing is unpacked. If a program ever opens these files, it needs limits of its own.
- The whole env file goes to every application container, so `scheduler` and `queue-worker` see its secrets too.
- An abandoned file (the process was killed between the disk write and the row insert) is never removed. An ordinary insert failure does clean the file up.
- Staging demo files live for 24 hours and are not recreated until the database volume is destroyed.
- The interface shows time in the browser's locale and time zone, while storage and the API use UTC.
- The rate limiters (uploads and deletions have separate limits) count per IP. Behind a proxy the count is only correct with the right `TRUSTED_PROXIES`.
- Soft-deleted documents stay in the `documents` table as rows with `deleted_at`. Published outbox rows (`document_deletion_events`) and `notification_deliveries` rows are not removed either. There is no pruning yet, so these tables grow with the number of uploads.
- Octane keeps the MySQL connection inside the worker. If the server closed it or restarted, reconnection relies on Laravel's standard retry on a lost connection; the project has no code of its own for it.
- The CSP forbids inline scripts and styles. A new template with `style=` or an inline `<script>` will break in the browser, and only a manual check or an E2E spec would catch it.
- All services run on one Compose host. The project adds no high availability for MySQL, Redis or RabbitMQ.
- Predis is written in PHP and a little slower than phpredis, but phpredis does not build on PHP 8.6.
- Physical cleanup works inside the `CLEANUP_TIME_BUDGET_SECONDS` budget (45 seconds) per run and does not promise to empty the expired queue within a minute. If files expire faster than that, the backlog of files to delete from disk grows. Logical expiration is not affected.
- Notifications are delivered at least once, so a consumer crash can produce a duplicate email. Normally the email arrives within seconds (the relay runs every 10 seconds), and while the broker is down it waits for the broker to come back. Events in `notifications.failed` are handled by hand.
- The `laravel-queue-rabbitmq` 15.0.2 library does not work with Laravel 13.46: its own consumer loop dies on the first message with `ArgumentCountError`, and there is no newer version. The project therefore carries `App\Queue\RabbitMQConsumer`, a copy of that loop on the current Worker API. Delete the class when a fixed library version is released.
- The health checks of `scheduler` and `queue-worker` verify that the process exists, not that it works. A hung but live process stays `healthy`. Docker restarts a container only when the process exits, not on `unhealthy`.
- There are no E2E specs in the repository yet (see [Running tests](#tests)): the scaffold is ready, and the project has no E2E coverage today. The specs are written in the last stage, by the project owner's decision.
- CI on GitHub is confirmed by one run triggered by a push to `main` (run 48840754920). The nightly scheduled run, publishing from a `v*` tag and the retention workflow were not part of that check.
- A `sha-<commit>` image does not exist for every commit: a new push to `main` cancels the tests of the previous run, and commits that change only documentation skip CI. The published image carries no provenance or SBOM. Trivy checks only HIGH and CRITICAL and ignores vulnerabilities that have no fix.
- Rolling an image back does not roll back migrations. The developer keeps the schema compatible between neighbouring releases (expand and contract).
- Zero-downtime rollout depends on an external Traefik and on the `docker-rollout` plugin, which has to be installed on the server. Requests longer than 53 seconds are cut off during a rollout (a 28-second pause plus the 25-second Caddy grace period).
- The rollout was verified by one smoke run on Docker Desktop (WSL, one host). Not verified: TLS and ACME on a real Traefik, pulling the image from the registry inside `deploy.sh` (the smoke test runs with `SKIP_PULL=1`), the whole `rollback.sh` (it takes the same path as `deploy.sh --rollback`), and external MySQL and Redis.
