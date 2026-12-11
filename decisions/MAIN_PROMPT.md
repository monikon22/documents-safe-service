# Implementation Task: PDF/DOCX File Storage Service (Documents Safe)

## 1. Objective

Implement a production-ready web application for uploading, storing, managing, and automatically deleting PDF and DOCX files with a limited retention period.

The original test assignment is provided as an attachment. Treat its functional and technical requirements as mandatory. The additional requirements below extend the original assignment.

Act as an experienced PHP Backend and DevOps engineer. Implement the complete application, infrastructure, automated tests, CI pipeline, and documentation rather than simply describing the implementation.

Prioritize maintainability, reliability, security, reproducibility, and simplicity. Avoid unnecessary abstractions and overengineering.

## 2. Technology stack

Use the following technologies:

- Latest stable Laravel version compatible with the selected PHP version.
- Latest stable and supported PHP 8.x version.
- Laravel Octane with FrankenPHP.
- MySQL.
- Redis.
- RabbitMQ.
- Laravel Scheduler.
- Laravel Blade.
- Bootstrap 5.
- jQuery.
- Vite.
- Docker and Docker Compose.
- Traefik integration.
- Mailpit.
- PHPUnit or Pest.
- Playwright.
- GitHub Actions.
- GitHub Container Registry (GHCR).

Verify the current stable versions and compatibility of all dependencies before implementation.

Do not replace Bootstrap and jQuery with Vue, React, Livewire, or another frontend framework.

Commit all dependency lockfiles and use reproducible dependency installation.

## 3. Functional requirements

### 3.1. File upload

Implement an asynchronous file uploader through the web interface using jQuery AJAX.

Requirements:

- Support PDF and DOCX files only.
- Default maximum file size: 10 MiB.
- Make the maximum file size configurable.
- Validate file extensions, MIME types, and actual file contents where applicable.
- Do not rely exclusively on client-side validation.
- Display upload progress.
- Display validation errors and upload results without reloading the page.
- Generate unique internal filenames.
- Preserve original filenames as metadata.
- Prevent filename collisions, path traversal, and executable file uploads.
- Store uploaded files in a private, persistent filesystem.
- Store file metadata in MySQL.

File metadata should include at least:

- Unique identifier.
- Original filename.
- Internal storage path.
- MIME type.
- File size.
- Upload timestamp.
- Expiration timestamp.

Use UTC internally for all timestamps.

### 3.2. File management page

Implement a separate page for managing uploaded files.

The interface must provide:

- A list of uploaded files.
- Original filename.
- File type.
- Human-readable file size.
- Upload date.
- Expiration date and remaining retention time.
- Manual file deletion.
- Confirmation before deletion.
- Pagination.
- Appropriate loading, empty, success, and error states.

Perform manual deletion asynchronously without a full page reload.

Use a clean, responsive Bootstrap interface. Keep the design professional and lightweight.

Do not introduce additional business features, authentication systems, or administrative modules unless explicitly required by the original assignment.

### 3.3. Automatic file expiration

Each uploaded file must expire exactly 24 hours after its upload by default.

Make the retention period configurable through an environment variable, for example:

`FILE_RETENTION_SECONDS=86400`

Use Laravel Scheduler to execute a dedicated expiration cleanup command at an appropriate interval, preferably every minute.

The implementation must:

- Identify expired files efficiently using indexed database columns.
- Process expired files in bounded batches.
- Remove expired files from persistent storage.
- Remove their metadata from the active file collection.
- Prevent concurrent deletion of the same file.
- Avoid overlapping cleanup executions.
- Handle files that are already missing from the filesystem.
- Support safe retries.
- Prevent duplicate logical deletion events.

Use the same application-level deletion service for both manual and automatic deletion.

Clearly document the difference between the logical expiration timestamp and the physical cleanup interval. Expired files must no longer be available through the application even if the next scheduled cleanup has not yet completed.

### 3.4. RabbitMQ and email notifications

Send an asynchronous email notification through RabbitMQ whenever a file is successfully deleted.

Notifications must be generated for both:

- Manual deletion.
- Automatic expiration.

The notification recipient must be configurable through an environment variable.

The deletion event should contain sufficient information for the notification:

- Unique event identifier.
- File identifier.
- Original filename.
- Deletion reason (`manual` or `expired`).
- Upload timestamp.
- Deletion timestamp.

Implement a dedicated RabbitMQ consumer using a maintained, Laravel-compatible AMQP integration.

Requirements:

- Durable queues.
- Persistent messages.
- Publisher confirmations.
- Explicit message acknowledgments.
- Bounded retries with backoff.
- Dead-letter handling for permanently failed messages.
- Graceful consumer shutdown.
- Structured error logging.
- Idempotent message processing where practical.

Ensure that temporary RabbitMQ unavailability does not cause deletion notifications to be silently lost.

Consider a lightweight transactional outbox implementation to ensure reliable event publication and reconciliation of incomplete deletion operations.

Do not assume that MySQL transactions can atomically roll back filesystem operations or RabbitMQ messages. Explicitly handle these consistency boundaries.

Document the delivery guarantees and limitations, including the possibility of duplicate delivery after a consumer failure.

The HTTP request must not synchronously send an email or wait for SMTP delivery.

## 4. Application architecture

Follow Laravel conventions and keep business logic separate from controllers.

Use appropriate Laravel components, including:

- Form Requests for validation.
- Eloquent models.
- Application services for file lifecycle management.
- Dedicated Artisan commands.
- Laravel Scheduler.
- Laravel Jobs or dedicated AMQP consumers.
- Laravel Mailables.
- Configuration files.
- Database migrations and seeders.

Keep controllers thin.

Follow SOLID, DRY, KISS, and YAGNI principles without introducing unnecessary architectural layers.

### 4.1. Laravel Octane and FrankenPHP

Laravel Octane with FrankenPHP is mandatory.

Do not use PHP-FPM, Apache, RoadRunner, or Swoole as the application runtime.

Configure FrankenPHP as a long-running application server. FrankenPHP (built on Caddy) is the only HTTP server in the stack: it serves both dynamic requests and compiled static assets. Do not add a separate web server or reverse proxy such as Nginx in front of it; production traffic reaches FrankenPHP through Traefik.

Ensure that the application is compatible with Octane's persistent worker lifecycle:

- Avoid request-specific state in persistent singletons.
- Prevent mutable global state from leaking between requests.
- Configure worker count and maximum requests per worker.
- Support graceful worker shutdown and reload.
- Configure appropriate request and upload limits.
- Handle database and Redis reconnections appropriately.
- Do not invoke environment variables directly outside Laravel configuration files.

Expose a dedicated application health endpoint.

Ensure that Laravel correctly recognizes the original scheme, host, and client address when running behind Traefik. Trust only the intended reverse proxy.

## 5. Docker infrastructure

Provide a production-oriented Docker Compose configuration and a separate staging override.

Suggested files:

- `Dockerfile`
- `docker-compose.yml`
- `docker-compose.staging.yml`
- `.dockerignore`
- `.env.example`
- `.env.staging`

### 5.1. Main Docker Compose stack

The main stack must include the following services:

| Service | Responsibility |
|---|---|
| app | Laravel Octane with FrankenPHP (dynamic requests and static asset delivery) |
| scheduler | Laravel Scheduler |
| rabbitmq | RabbitMQ message broker |
| queue-worker | RabbitMQ message consumption and email delivery |

The `app`, `scheduler`, and `queue-worker` services must use exactly the same application Docker image.

Define the application image build configuration only once, on the primary application service.

Other application services must reference the same image name and tag without independently declaring duplicate build configurations.

Running `docker compose build` must not build the application image separately for each service.

Use service-specific commands or entrypoints to determine the container's runtime responsibility.

The application image contains the matching compiled frontend assets; there is no separate web server image.

Use the official RabbitMQ image. Do not bundle RabbitMQ into the PHP application image.

### 5.2. Optional internal database services

Implement a Docker Compose profile named `internal-dbs`.

When `COMPOSE_PROFILES=internal-dbs` is enabled, the following services must additionally start:

- `mysql`
- `redis`

Both services must use persistent named volumes.

For MySQL:

- Use the latest stable official MySQL image available at implementation time.
- Select and document a concrete version tag rather than relying on an unbounded `latest` tag.
- Configure the database name, user, and password through environment variables.
- Configure a meaningful health check.
- Use persistent database storage.
- Configure the appropriate character set and collation.

For Redis:

- Use the latest stable official Redis image compatible with the application.
- Enable AOF persistence.
- Configure a persistent volume.
- Configure authentication where appropriate.
- Use a meaningful health check.

Without the `internal-dbs` profile, the application must support externally hosted MySQL and Redis instances using environment-based configuration.

Ensure that disabled profile services do not invalidate the default Compose configuration through unconditional `depends_on` declarations.

Verify the Compose configuration with and without the profile enabled.

### 5.3. Persistent storage

Use named Docker volumes for:

- Uploaded files.
- MySQL data.
- Redis data.
- RabbitMQ data.

Ensure that the application, scheduler, and queue consumer can access the same persistent file storage where required.

Do not store uploaded files exclusively inside the writable container layer.

Application restarts, image updates, and container recreation must not remove uploaded files or database contents.

### 5.4. Docker image optimization

Use multi-stage Docker builds.

Requirements:

- Separate Composer dependency installation from application source copying to optimize layer caching.
- Separate Node.js frontend build stages from runtime stages.
- Use `composer install` and `npm ci` with committed lockfiles.
- Optimize Composer autoloading.
- Exclude development dependencies from production images.
- Exclude Node.js, frontend development tooling, and unnecessary build dependencies from runtime images.
- Use BuildKit cache mounts where appropriate.
- Use a non-root runtime user wherever technically feasible.
- Configure correct filesystem ownership and permissions.
- Use exec-form commands and proper signal handling.
- Never bake secrets or environment files containing credentials into Docker images.

The resulting images must be suitable for both local deployment and GitHub Container Registry publication.

Build the backend code and the frontend assets into the same application image from the same source revision so that Blade templates and the frontend asset manifest remain consistent.

## 6. FrankenPHP HTTP server and frontend assets

### 6.1. FrankenPHP (Caddy) configuration

FrankenPHP, through its embedded Caddy server, is the only HTTP server of the application. Configure it (for example with a custom Caddyfile passed to Octane) so that it:

- Serves compiled static frontend assets directly from the public directory without booting Laravel.
- Passes dynamic requests to the Octane worker.
- Supports asynchronous file uploads.
- Configures request body size and reasonable timeout limits.
- Configures compression where appropriate.
- Exposes a health endpoint.
- Prevents direct access to sensitive application files and private uploaded files: only the `public/` directory is web-accessible, and dotfiles are denied.

Do not add Nginx, Apache, FastCGI, or PHP-FPM to the stack.

### 6.2. Asset versioning and caching

Use Vite to bundle Bootstrap, jQuery, CSS, JavaScript, and other frontend assets.

Requirements:

- Use content-based hashes in generated asset filenames.
- Use Laravel's Vite manifest integration.
- Avoid runtime dependencies on external CDNs.
- Configure long-term caching for content-hashed assets.
- Use `Cache-Control: public, max-age=31536000, immutable` for immutable versioned assets.
- Do not apply immutable caching to HTML, API responses, or unversioned resources.
- Ensure that frontend changes invalidate the corresponding cached assets automatically.
- Ensure the asset manifest and actual compiled assets always belong to the same build.

The maximum upload size enforced by Laravel must remain consistent with PHP and FrankenPHP (Caddy) limits, accounting for multipart request overhead.

## 7. Traefik integration

Configure Traefik Docker provider labels on the `app` service.

The application must support deployment behind an existing external Traefik instance.

Make the following settings configurable through environment variables:

- `TRAEFIK_ENABLED`
- `TRAEFIK_ROUTER_NAME`
- `TRAEFIK_DOMAIN`
- `TRAEFIK_NETWORK`
- `TRAEFIK_ENTRYPOINTS`
- `TRAEFIK_TLS_ENABLED`
- `TRAEFIK_CERT_RESOLVER`

Support three deployment modes:

1. HTTP without TLS.
2. HTTPS using an existing TLS certificate.
3. HTTPS with automatic certificate issuance through a configured Traefik ACME certificate resolver.

Omit certificate resolver labels when automatic certificate generation is disabled.

Do not rely on unsupported conditional expressions in Docker Compose variable interpolation. Use a dedicated Compose override or another reliable configuration mechanism where necessary.

Ensure that the `app` service joins the configured external Traefik network when Traefik integration is enabled.

Local and staging deployments must remain functional without an external Traefik instance or a pre-existing external Docker network.

Do not expose internal application, database, Redis, or RabbitMQ ports publicly unless explicitly required.

## 8. Staging environment

Provide a dedicated staging Docker Compose override.

The staging environment must be self-contained and suitable for:

- Local development.
- Manual acceptance testing.
- Automated integration testing.
- Playwright E2E testing.
- GitHub Actions.

The staging environment must enable the `internal-dbs` profile by default.

It must include:

- Laravel application (Octane + FrankenPHP).
- Scheduler.
- RabbitMQ.
- Queue consumer.
- MySQL.
- Redis.
- Mailpit.

### 8.1. Database initialization

Automatically initialize the staging database during startup.

Run:

`php artisan migrate --force`

and the appropriate staging database seeder.

Implement database initialization as a dedicated one-shot initialization service or another reliable mechanism that guarantees migrations are executed once per deployment rather than concurrently by every application container.

The initialization service must reuse the shared application image.

Ensure that:

- MySQL is ready before running migrations.
- Database initialization completes before dependent application services start.
- Seeders are idempotent.
- Restarting the staging stack does not duplicate seed records.
- Existing user data is not destroyed.
- `migrate:fresh` is never executed automatically.
- Staging seeders are not executed in production.

Provide deterministic test fixtures, including valid PDF and DOCX files where appropriate.

If seeded database records reference uploaded files, the corresponding files must actually exist in persistent storage.

### 8.2. Email testing with Mailpit

Use Mailpit as a lightweight local SMTP testing server.

Configure the staging environment to send emails through:

- SMTP host: `mailpit`
- SMTP port: `1025`

Expose the Mailpit web interface on port `8025`, bound to localhost by default.

Mailpit must provide:

- SMTP message reception.
- Email preview through the web interface.
- API access for automated testing.
- Verification of deletion notification recipients and content.

Do not configure external SMTP relay or real email delivery in staging.

The full notification flow must be testable:

File deletion → deletion event → RabbitMQ → queue consumer → Laravel Mail → Mailpit.

Production email delivery must be configurable through standard Laravel mail environment variables.

## 9. Environment configuration

Provide two fully documented environment configuration templates.

### 9.1. `.env.example`

Use production-oriented defaults and placeholders.

It must contain all environment variables required for:

- Laravel.
- Application URL.
- Octane and FrankenPHP.
- Docker image names and tags.
- File storage.
- Upload limits.
- File retention.
- MySQL.
- Redis.
- RabbitMQ.
- Email notifications.
- SMTP.
- Traefik.
- Docker Compose profiles.

Do not include real credentials.

### 9.2. `.env.staging`

Provide a ready-to-use staging configuration targeting services within the same Docker Compose stack.

Use appropriate values such as:

- `APP_ENV=staging`
- `APP_DEBUG=false`
- `COMPOSE_PROFILES=internal-dbs`
- `DB_HOST=mysql`
- `REDIS_HOST=redis`
- `RABBITMQ_HOST=rabbitmq`
- `MAIL_HOST=mailpit`
- `MAIL_PORT=1025`
- `TRAEFIK_ENABLED=false`

Use explicitly non-production credentials for local testing.

Provide a safe mechanism for generating and persisting the Laravel application key.

Ensure that environment variables are correctly passed both to Docker Compose interpolation and to the application runtime.

Document how to start the staging environment using a command similar to:

`docker compose --env-file .env.staging -f docker-compose.yml -f docker-compose.staging.yml up -d --build`

The staging environment must not require manually installing PHP, Composer, Node.js, MySQL, Redis, or RabbitMQ on the host.

## 9.3. Makefile and deployment automation

Provide a root-level `Makefile` as the unified entry point for managing production and staging environments.

The Makefile must abstract Docker Compose commands, environment-specific configuration, deployment procedures, database initialization, and automated test execution.

### Environment configuration

Support two isolated environments:

| Environment | Environment file | Compose configuration |
|---|---|---|
| Production | `.env` | `docker-compose.yml` |
| Staging | `.env.staging` | `docker-compose.yml` + `docker-compose.staging.yml` |

Requirements:

- Use `.env.example` as the production environment configuration template.
- Automatically select the appropriate environment file and Compose configuration.
- Allow overriding environment file paths, Docker image tags, and Compose project names through Make variables.
- Use distinct Compose project names to prevent conflicts between production and staging containers, networks, and volumes.
- Respect `COMPOSE_PROFILES` defined in the selected environment file.
- Ensure that staging always enables the `internal-dbs` profile by default.
- Validate the existence and correctness of the required environment files before executing deployment commands.
- Never overwrite existing environment files or expose secrets in command output.

### Required Makefile targets

| Command | Description |
|---|---|
| `make help` | Display available commands and their descriptions |
| `make production` | Initialize and start the production environment |
| `make staging` | Build, initialize, and start the staging environment |
| `make production-deploy` | Deploy a new production release using zero-downtime rollout |
| `make production-rollback TAG=<tag>` | Roll back to a previously published release |
| `make staging-deploy` | Rebuild and update the staging environment |
| `make production-pull` | Pull production images from GHCR |
| `make staging-build` | Build staging Docker images |
| `make production-stop` | Stop the production environment |
| `make staging-stop` | Stop the staging environment |
| `make production-logs` | Display production container logs |
| `make staging-logs` | Display staging container logs |
| `make production-status` | Display production service status |
| `make staging-status` | Display staging service status |
| `make production-migrate` | Execute production database migrations |
| `make staging-migrate` | Execute staging database migrations |
| `make staging-seed` | Execute staging database seeders |
| `make test` | Execute the complete automated test suite |
| `make test-unit` | Execute unit tests |
| `make test-integration` | Execute integration tests |
| `make test-e2e` | Execute Playwright E2E tests |
| `make test-e2e-affected` | Execute affected Playwright specs |
| `make lint` | Execute code style checks |
| `make analyse` | Execute static analysis |
| `make ci` | Execute local CI validation |

### Production deployment and zero downtime

Use the `wowu/docker-rollout` Docker CLI plugin to implement zero-downtime production deployments.

Official repository:

https://github.com/wowu/docker-rollout

Use the plugin's documented CLI syntax:

`docker rollout --env-file .env -f docker-compose.yml <service>`

Verify the plugin version and availability before starting a production deployment. Document the installation procedure and use a pinned, compatible plugin version.

The production deployment process must:

1. Validate environment variables and Docker Compose configuration.
2. Prevent concurrent deployment executions using an appropriate deployment lock.
3. Pull the selected application image version from GHCR.
4. Verify that the pulled application image belongs to the requested release (for example through OCI revision/version labels).
5. Start missing infrastructure services without unnecessarily recreating existing containers.
6. Execute database migrations once using the new application image.
7. Perform a health-check-based rolling update of the HTTP application services using `docker rollout`.
8. Update background services separately.
9. Verify application readiness and service health.
10. Record the successfully deployed release for subsequent rollback operations.

Do not use `docker compose down` or an unconditional `docker compose up -d` for the entire production stack during routine deployments.

Do not restart MySQL, Redis, or RabbitMQ during application releases unless explicitly required.

### Zero-downtime compatibility

Ensure that the `app` service supports temporary horizontal scaling during deployment.

Requirements:

- Do not define fixed container names for horizontally scalable services.
- Do not bind scalable production services to fixed host ports.
- Route production traffic through Traefik.
- Configure meaningful readiness and health checks.
- Configure graceful shutdown and request draining.
- Use an appropriate container stop grace period.
- Ensure that Traefik stops routing to an old `app` container (for example through a failing health check during draining) before that container is stopped.
- Prevent incoming traffic from reaching application instances that are not ready.
- Allow existing requests, including active file uploads, to complete before terminating old containers.
- Ensure that sessions, cache, and uploaded files remain available across application replicas.
- Prevent frontend asset inconsistencies during the temporary coexistence of old and new application versions.
- Preserve previously published content-hashed frontend assets for a sufficient transition period.

Database migrations must be backward-compatible with both the currently running and newly deployed application versions.

Use the expand-and-contract migration approach when introducing potentially incompatible schema changes.

Do not execute destructive database migrations as part of an ordinary zero-downtime deployment.

### Background services deployment

Do not apply rolling updates indiscriminately to every Docker Compose service.

- `app`: health-check-based rolling updates.
- `scheduler`: controlled recreation with overlap prevention.
- `queue-worker`: graceful shutdown and recreation, allowing active jobs to complete or be safely retried.
- `rabbitmq`, `mysql`, `redis`: excluded from routine application deployments.
- Database initialization service: execute once per deployment when required.

Ensure that deploying a new release does not interrupt scheduled operations unnecessarily, duplicate deletion events, or lose queued messages.

### Production rollback

Implement rollback support through immutable GHCR image tags.

The rollback command must:

- Accept an explicit release tag or commit SHA.
- Pull the corresponding application image.
- Verify image availability and that the image belongs to the requested release.
- Restore the selected application version using the same rolling deployment mechanism.
- Preserve persistent volumes and application data.
- Update background services to the selected release.
- Verify application health after rollback.

Do not automatically roll back database migrations. Document schema compatibility requirements and cases where manual intervention is required.

If a new application container fails its health check during deployment, preserve the healthy existing instances and terminate the deployment with a non-zero exit code.

### Staging deployment

The `make staging` command must start a fully functional staging environment from a fresh repository checkout.

It must:

- Load `.env.staging`.
- Enable the `internal-dbs` profile.
- Build the required Docker images without duplicate application image builds.
- Start MySQL, Redis, RabbitMQ, and Mailpit.
- Execute database migrations and idempotent staging seeders.
- Start application services.
- Wait until the environment is healthy and ready.
- Display the application URL and Mailpit web interface URL.

Zero-downtime deployment is not required for staging.

Staging must support ordinary Docker Compose recreation to simplify local development and automated testing.

### CI/CD integration

Reuse Makefile targets in GitHub Actions wherever practical to ensure consistency between local and CI execution.

Avoid duplicating deployment, testing, and initialization logic between the Makefile and GitHub Actions workflows.

Keep the Makefile lightweight. Move complex deployment logic into dedicated shell scripts under `scripts/` when appropriate.

Ensure that all scripts:

- Handle errors explicitly.
- Return meaningful exit codes.
- Support non-interactive execution.
- Avoid silently ignoring failed commands.
- Do not expose credentials.
- Are compatible with Linux-based production and GitHub Actions environments.

### Deployment verification

Implement an automated deployment smoke test that continuously sends HTTP requests while a new application release is being rolled out.

Verify:

- No failed HTTP requests during a successful rollout.
- No unexpected HTTP 502 or 503 responses.
- Successful file uploads during deployment.
- Availability of versioned frontend assets.
- Preservation of uploaded files.
- Successful recovery when a new container fails its readiness check.

Do not claim zero-downtime support solely because the deployment uses the `docker rollout` plugin. Validate the complete deployment lifecycle under continuous traffic.

Document all Makefile targets, deployment procedures, rollback limitations, required dependencies, and environment configuration in both `README.md` and `README.ru.md`.

## 10. Automated testing

Implement comprehensive automated test coverage.

Prioritize meaningful behavioral coverage over artificially inflated coverage metrics.

### 10.1. Unit tests

Cover application-level business logic, including:

- File validation.
- File expiration calculations.
- Internal filename generation.
- Deletion reason handling.
- Notification payload generation.
- Idempotency.
- Retry behavior.
- Storage error handling.
- Invalid file handling.

Use appropriate Laravel testing facilities.

### 10.2. Feature and integration tests

Test:

- Valid PDF and DOCX uploads.
- Unsupported file formats.
- Invalid MIME types.
- Corrupted or disguised files.
- Maximum file size boundaries.
- File metadata persistence.
- File listing and pagination.
- Manual deletion.
- Automatic expiration.
- Attempts to delete nonexistent files.
- Concurrent deletion attempts.
- Persistent filesystem operations.
- RabbitMQ event publication.
- RabbitMQ consumer behavior.
- Notification delivery.
- Temporary broker unavailability and recovery.
- Application health endpoints.

Run database integration tests against MySQL rather than relying exclusively on SQLite.

Use real RabbitMQ and Redis services for infrastructure integration tests where appropriate.

Use mocks only where they provide meaningful unit-level isolation.

### 10.3. Playwright E2E tests

Implement maximum practical E2E coverage for all user-facing application workflows.

Cover at least:

- Navigation between pages.
- Asynchronous PDF upload.
- Asynchronous DOCX upload.
- Upload progress.
- Validation errors.
- Invalid file types.
- Oversized files.
- Files appearing in the management page.
- Persistence after page reload.
- Manual deletion confirmation.
- Manual deletion cancellation.
- Successful deletion.
- Automatic expiration.
- Empty states.
- Pagination.
- Error states.
- Responsive layouts.
- Email notification delivery through the real RabbitMQ and Mailpit integration.

Use Mailpit's API to verify notification delivery, recipients, message contents, and deletion reasons.

Do not wait 24 hours during automated tests. Use deterministic expired fixtures, controlled timestamps, or dedicated test commands.

Avoid fixed sleeps and flaky timing assumptions.

Use stable selectors and proper Playwright assertions.

Ensure test data isolation and deterministic cleanup between test runs.

Run the full E2E suite across Chromium, Firefox, and WebKit during nightly testing, provided that the application supports these browsers.

### 10.4. Affected E2E test selection

On push, execute only the Playwright specs affected by the changes whenever this can be determined safely.

Implement a maintainable affected-test selection mechanism based on Git changes and the mapping between application components and test suites.

Use Playwright's `--only-changed` capability where appropriate, but do not rely exclusively on it because PHP backend changes may not be represented in the JavaScript test dependency graph.

The selection mechanism must account for changes to:

- Routes.
- Controllers.
- Application services.
- Models.
- Database migrations.
- Blade templates.
- Frontend JavaScript and CSS.
- Laravel configuration.
- Shared test fixtures.
- Docker and infrastructure configuration.
- Dependency lockfiles.

Fall back to the complete E2E suite when:

- Shared application infrastructure changes.
- Global dependencies change.
- The affected specs cannot be determined reliably.
- A valid Git comparison base is unavailable.
- The workflow is triggered by a nightly schedule.

Correctness is more important than minimizing the number of executed tests.

Log the selected specs and the reasons for their selection.

Never silently skip all E2E tests when relevant application changes are detected.

## 11. GitHub Actions CI/CD

Implement GitHub Actions workflows under `.github/workflows/`.

### 11.1. CI triggers

Configure workflows to run on:

- `push`
- `pull_request`
- `schedule` for nightly runs
- `workflow_dispatch`

Use an appropriate nightly UTC schedule and document it.

Implement concurrency control to cancel superseded CI runs where safe.

Do not cancel package cleanup or publication operations in a way that could leave inconsistent release tags.

### 11.2. CI pipeline stages

The pipeline must include:

1. Repository checkout with sufficient Git history for affected-test detection.
2. Dependency installation with caching.
3. PHP code style validation using Laravel Pint.
4. Static analysis using PHPStan with Larastan.
5. Unit tests.
6. Feature and integration tests.
7. Frontend asset compilation.
8. Docker image builds.
9. Staging environment startup.
10. Database migration and seeding verification.
11. Application readiness verification.
12. Playwright E2E tests.
13. Test report and failure artifact collection.
14. Docker image publication after successful validation.
15. Environment cleanup.

Parallelize independent jobs where practical.

The staging environment used by CI must be equivalent to the documented local staging environment.

Use the same application image across all application services.

Where practical, test the exact image digests that will subsequently be published rather than rebuilding unverified release images.

### 11.3. Docker image caching

Use Docker Buildx and BuildKit.

Implement:

- GitHub Actions build cache or registry-backed build cache.
- Separate cache scopes for the application image and other build targets (for example the development/test image).
- Efficient Composer dependency caching.
- Efficient Node.js dependency caching.
- Reuse of unchanged Docker build stages.
- Deterministic dependency installation from lockfiles.

Avoid rebuilding the same application image independently for app, scheduler, and queue-worker.

### 11.4. GHCR publication

Publish custom Docker images to GitHub Container Registry:

- `ghcr.io/<owner>/<repository>-app`

Use appropriate image tags:

- Immutable Git commit SHA tags.
- Semantic version tags when applicable.
- Branch-specific tags where appropriate.
- `latest` only for successfully validated builds from the default branch.

Do not republish unmodified third-party images such as MySQL, Redis, RabbitMQ, or Mailpit.

Use `GITHUB_TOKEN` with explicitly scoped permissions.

Do not expose registry credentials to untrusted pull request workflows.

Ensure image publication occurs only after the required tests have passed.

### 11.5. Container image retention

Implement automated cleanup of obsolete GHCR package versions.

Make the retention policy configurable.

Suggested defaults:

- Retain at least the 10 most recent successful image versions.
- Retain stable semantic version releases.
- Retain images referenced by protected deployment tags.
- Remove obsolete untagged and temporary images older than 30 days.

Do not remove images that are still referenced by protected tags or required for rollback.

Account for multi-platform manifests and image attestations when identifying removable versions.

Execute retention cleanup as a dedicated scheduled workflow with the required package permissions.

Provide a dry-run mechanism and clear cleanup logs.

### 11.6. Nightly workflow

The nightly workflow must execute:

- Complete unit test suite.
- Complete integration test suite.
- Complete Playwright E2E suite.
- Cross-browser E2E validation.
- Docker image build verification.
- Dependency security audits.
- Container image vulnerability scanning.
- Appropriate scheduled image retention tasks.

Do not restrict nightly testing to affected specs.

Upload useful diagnostic artifacts on failure, including:

- Playwright HTML reports.
- Screenshots.
- Traces.
- Test results.
- Relevant Docker Compose logs.

Ensure diagnostic artifacts do not expose secrets.

Do not automatically deploy or publish dependency updates that have not been committed and reviewed.

## 12. Security and reliability

Implement reasonable production security defaults.

Requirements:

- Server-side file validation.
- CSRF protection.
- XSS prevention.
- SQL injection prevention.
- Path traversal protection.
- Secure internal filename generation.
- Private file storage.
- Safe DOCX archive inspection with resource limits.
- Appropriate upload rate limiting.
- Restricted container privileges.
- Secure reverse proxy configuration.
- No committed production secrets.
- No public database or message broker exposure.
- Persistent storage.
- Graceful container shutdown.
- Meaningful health checks.
- Bounded retries.
- Structured application logging.

Use standard Laravel security mechanisms rather than custom implementations where possible.

Configure logs to be compatible with Docker logging.

Do not introduce unnecessary monitoring infrastructure, Kubernetes, or additional external services for this assignment.

## 13. Documentation

Provide two complete and synchronized README files:

- `README.md` — English.
- `README.ru.md` — Russian.

Include links for switching between language versions.

Both documents must explain:

- Project purpose.
- Implemented functionality.
- Technology stack.
- Architecture overview.
- Docker service responsibilities.
- File upload and expiration lifecycle.
- RabbitMQ notification lifecycle.
- Staging installation.
- Production installation.
- External database configuration.
- The `internal-dbs` profile.
- Environment variables.
- Database initialization.
- Persistent volumes.
- Mailpit usage.
- Traefik integration.
- TLS configuration.
- Frontend asset versioning and caching.
- Test execution.
- Affected E2E test selection.
- CI/CD pipeline.
- GHCR image publication.
- Image retention policy.
- Updating and rolling back Docker images.
- Troubleshooting.
- Known limitations and architectural trade-offs.

Include Mermaid diagrams where they improve understanding, particularly for the application architecture and file deletion notification flow.

Provide actual working commands rather than generic instructions.

Keep documentation concise, technically accurate, and consistent with the implementation.

## 14. Acceptance criteria

The implementation is considered complete only when:

- The staging stack starts successfully from a fresh repository checkout.
- No host-level PHP or Node.js installation is required.
- MySQL migrations and staging seeders run automatically.
- Laravel is served through Octane and FrankenPHP.
- FrankenPHP serves content-hashed static assets with appropriate cache headers.
- PDF and DOCX files can be uploaded asynchronously.
- Uploaded files survive container recreation.
- File metadata is correctly stored in MySQL.
- Files expire automatically after the configured retention period.
- Manual deletion works correctly.
- Both deletion mechanisms produce RabbitMQ notifications.
- The queue consumer delivers notifications to Mailpit.
- Temporary RabbitMQ failures do not silently discard notifications.
- The default Compose stack supports external MySQL and Redis.
- The `internal-dbs` profile starts persistent internal MySQL and Redis services.
- The shared application Docker image is built only once per build invocation.
- Traefik integration supports configurable domains and optional TLS certificate issuance.
- Unit, integration, and E2E tests pass.
- Affected E2E test selection works correctly.
- Nightly workflows run the full test suite.
- GHCR publication and retention workflows are correctly configured.
- English and Russian documentation accurately describe the implemented project.

## 15. Implementation workflow

Before making changes, inspect the existing repository and the original test assignment.

Then:

1. Identify functional requirements, infrastructure requirements, and acceptance criteria.
2. Verify dependency compatibility and select concrete versions.
3. Establish the application architecture and repository structure.
4. Implement the application functionality.
5. Implement Docker infrastructure and staging configuration.
6. Implement automated tests.
7. Implement GitHub Actions workflows.
8. Write the documentation.
9. Run all available validation commands.
10. Review the entire implementation for security, correctness, maintainability, and compliance with the original assignment.

Do not stop after producing an implementation plan. Continue until the actual implementation is complete.

Do not leave placeholder implementations, TODO comments representing unfinished requirements, mocked production services, or nonfunctional CI steps.

Do not claim that tests, builds, or workflows have passed unless they have actually been executed successfully.

If the execution environment prevents a particular validation step, explicitly document the limitation and provide the exact command required to reproduce the validation.

At the end, provide a concise implementation summary containing:

- Implemented functionality.
- Architecture decisions.
- Selected dependency versions.
- Executed tests and their results.
- Docker build and startup results.
- Known limitations.
- Any deviations from the original requirements.

The final repository should demonstrate the quality of work expected from an experienced Middle PHP developer with strong infrastructure and DevOps competencies.