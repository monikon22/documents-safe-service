# Stage 03b: test execution performance

## Implemented functionality

- `TEST_IMAGE` (default `documents-safe-dev:local`) names the image of the `tests` service, like `IMAGE_TAG` and `STAGING_PROJECT`. Exported shell variables win over `.env.staging` in Compose interpolation (checked with `STAGING_HTTP_PORT`).
- `dev` target no longer builds on `app`: new `vendor-dev` stage (lock files only) plus the source COPYs and `composer dump-autoload`. A PHP-only change rebuilds only the trailing COPY and autoload layers (about 3 s); `app` is unchanged and rebuilds only from `COPY app` on.
- `make test` and `make ci` build the image once (`make test-image`) and run the steps with `SKIP_BUILD=1`. Single targets still build.
- Integration suites run with `artisan test --parallel --processes=${TEST_PROCESSES:-2}` (`1` is serial). Unit stays serial.
- `documents:cleanup` drains expired documents in bounded batches within `CLEANUP_TIME_BUDGET_SECONDS` (default 45).

## Decisions and rationale

- **PHPUnit 12.5 to 13.5.** `brianium/paratest` 7.20 is the last line for PHPUnit 12.5 and excludes PHP 8.6; 7.25+ supports 8.6 but needs PHPUnit ^13.3.4 (resolver alone picks the 0.4.3 stub). Plan section 2 allows `^12.5 or ^13`. Only dev entries of `composer.lock` changed (runtime `packages` identical). Result: paratest 7.31.0, phpunit 13.5.2.
- **Default 2 workers, not the CPU count (16).** Every worker boots the app and runs `migrate:fresh` on its own database, and MySQL serialises that DDL. Tests-only time, no other stack running: 16 workers 7.8 to 9.7 s, 8 workers 11.6 to 12.0 s, 4 workers 3.3 to 3.8 s, 3 workers 3.1 to 3.3 s, 2 workers 2.5 to 2.8 s, serial 3.5 s. The gain is small today; it grows with the suite. `TEST_PROCESSES` overrides.
- **Unit stays serial:** 2.8 to 2.9 s serial against 3.1 to 3.6 s with 2 or 4 workers (end to end).
- **Fixed sleeps removed from the race test.** `ConcurrentDeletionTest` waited 4 s per scenario, 12 of 16 s of the Feature and Integration suites. Children now print `ready` after booting and wait for a line on stdin; the parent releases all at once. Suites: 17 s to about 5 s serial. They use the worker database (`DB_DATABASE` from config).
- **MySQL grant.** `GRANT ... ON \`documents\_test%\`.*` in `docker/mysql/init/01-test-database.sql`. `run-tests.sh` creates and drops `documents_test_probe` as the app account and prints the `make staging-destroy` hint on failure (seen on the old volume before it was recreated).
- **Redis, storage:** only `HealthEndpointTest` touches Redis (a ping); `Storage::fake` is per-token in Laravel; other tests use random temp dirs. Nothing needed per-process.
- **`--parallel` must come before `--testsuite`:** Symfony stops parsing at the first unknown option and `artisan test` would pass `--parallel` to plain PHPUnit.
- **Pint and PHPStan.** `pint --parallel` (experimental): 1.3 s against 1.45 s, not used. PHPStan parallel is its default; single-process `--debug` gave the same 5 to 6 s, so `phpstan.neon` is unchanged (16 CPUs).
- **Lint and analyse concurrently:** not implemented. With the image built, lint costs about 3 s, so the gain is at most 3 s against interleaved output.
- **Cleanup.** Reconciliation (one bounded batch) now runs before the claim loop, so documents claimed in the run are not retried in it and no id list grows with the backlog. The loop uses `hrtime`, not `now()` (tests freeze time). Budget 0 means one batch; `--budget` overrides.

## Modified components

`docker-compose.test.yml`, `scripts/compose.sh`, `scripts/run-tests.sh`, `Makefile`, `Dockerfile`, `docker/mysql/init/01-test-database.sql`, `composer.json`, `composer.lock`, `tests/Feature/Documents/ConcurrentDeletionTest.php`, `DocumentCleanupService`, `CleanupDocuments`, `DocumentTestingController`, `config/documents.php`, `.env.example`, `.env.staging`, `DocumentCleanupTest`, plan 3.8.

## Validation

Seconds, WSL to Docker Desktop, 16 CPUs. "cold" is the first run after a source-only change, "warm" an immediate rerun. Cells were not all repeated; the owner asked to stop benchmarking. Another stack (`documents-safe-smoke`) ran during some of the later runs, marked (S).

| Target | Baseline cold | Baseline warm | After cold | After warm | Workers |
|---|---|---|---|---|---|
| `make lint` | not measured | 8.9 | not measured | 7.2 (2.9 with the image reused) | 1 |
| `make analyse` | not measured | 14.3 | not measured | 11.3 (6.5 reused) | PHPStan default |
| `make test-unit` | 30.3 | 10.0 | not measured (image rebuild about 3 s) | 7.6 (2.6 reused) | 1 |
| `make test-integration` | not measured | 28.4 | not measured | about 10 (after the race fix) | 2 |
| `make ci` | 101.9 | 65.1 | 69.1 (S) | 42.2, 47.2 (S, last run) | 2 |

The baseline `ci` cold run includes the composer install the old layer order repeated. Warm `ci` runs under load from the smoke stack gave 69 and 96 s. Final check: `make ci` passed (Unit 61 tests, Feature and Integration 92 tests including cleanup additions: `OK (92 tests, 478 assertions)` is the parallel integration run).

Flakiness: the integration suite passed 5 of 5 times with 2 workers, 3 of 3 with 4 workers, 3 of 3 serially, plus once each with 16 and 8 workers (fresh volume included).

## Commits

- `build(test): make the test image name configurable`
- `build(docker): keep dev dependencies in their own cached layer`
- `build(make): build the test image once per aggregate run`
- `test(documents): release racing processes with a barrier instead of a fixed delay`
- `test: run integration tests in parallel with paratest`
- `fix(cleanup): drain expired documents in bounded batches within a time budget`
- `docs(stage-03b): record test performance decisions`

## Known limitations

- PHPUnit 13 is a major bump; Stage 04 merges against a changed `composer.lock`.
- Existing `mysql-data` volumes need `make staging-destroy` for the `documents_test%` grant.
- Parallel gain is about 1 s on today's 92 tests; timings on this machine are noisy.
- Pint `--parallel` and lint/analyse concurrency were measured or estimated, not adopted.

## Orchestrator review

Accepted. The owner asked to cut benchmarking short; cells marked "not measured" were intentionally left. `AGENTS.md` (parallel-safe testing guideline, owner request) reviewed: concrete, matches the implementation. PHPUnit 12.5 → 13.5 (dev only) required by paratest on PHP 8.6 — accepted. Verified by the orchestrator on fully merged `main` (`37fc48c`, Stages 03b + 04 + 07 + 09): `make staging-destroy && make ci` → exit 0 in 64 s; Pint 109 files PASS, PHPStan no errors, Unit 88 passed (178 assertions), Feature+Integration in parallel OK (130 tests, 719 assertions), including Stage 04's real-RabbitMQ tests.
