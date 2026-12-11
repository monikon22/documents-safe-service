# Notes for AI agents

## Writing parallel-safe tests

The integration suites (Feature, Integration) run in parallel workers. The unit suite runs serially. A test that only works when it runs alone is a bug.

### How to run

- Use `make test-unit`, `make test-integration`, `make lint`, `make analyse`, or `make ci` for everything. No host PHP, no composer on the host, no bind mounts of the source tree: the image is built from the repo and the code is baked in.
- `make test` and `make ci` build the test image once. A single target builds it itself.
- Workers: `TEST_PROCESSES=4 make test-integration` (default 2, `1` is serial). Do not raise it without measuring: every worker migrates its own database and MySQL serialises that.
- A worktree or a second checkout needs its own image and stack names: `TEST_IMAGE`, `STAGING_PROJECT`, `IMAGE_TAG`, and the port variables `STAGING_HTTP_PORT`, `MAILPIT_UI_PORT`, `RABBITMQ_UI_PORT`.
- One test or file: `make test-integration` has no filter argument. Run the container directly and put `--parallel` first if you use it:
  `bash scripts/compose.sh staging --test run --rm -T tests php artisan test --filter=DocumentCleanupTest`
  (needs `make staging` services up, or at least MySQL, for database tests). Unit tests need no services.
- A MySQL volume that predates `docker/mysql/init` cannot create worker databases; `run-tests.sh` says so and the fix is `make staging-destroy`.

### Rules

- **Database.** A test class that uses `RefreshDatabase`, `DatabaseTransactions`, `DatabaseTruncation` or `DatabaseMigrations` runs on its worker's database, `documents_test_test_N`. A class without one of them uses the shared `documents_test`, so it must not write there. Do not hardcode `documents_test`; read `config('database.connections.mysql.database')`.
- **Child processes** (`proc_open`, `Process`) do not inherit config changes made in the test. Pass the worker database as `DB_DATABASE` in their environment, like `ConcurrentDeletionTest::raceProcesses()`.
- **Suffixes.** Anything shared between workers gets `ParallelTesting::token()` in its name: Redis keys or databases, queue names in RabbitMQ, files outside a temp dir, cache prefixes. Today only the health check touches Redis (a ping), so nothing is suffixed yet. Add the suffix with the first test that writes.
- **Storage.** Use `Storage::fake('documents')` (Laravel makes the root per worker) or a random directory under `sys_get_temp_dir()` removed in `tearDown`. Never write to `storage/app/private` or `public/build`.
- **No fixed sleeps.** Wait for a condition: poll with a deadline, or use a barrier. The race test starts children that print `ready` and wait for a line on stdin, so they start together after they have booted. A `sleep(4)` there cost 12 seconds per run.
- **Time.** `travelTo()` freezes `now()`. Measure real durations with `hrtime(true)`.
- **Independence.** Create the data a test needs inside the test, through factories. Do not rely on the order of tests, on rows from another test, or on a database that is not empty after a failed run. Clean up what a committed (non-transaction) test leaves behind, as `ConcurrentDeletionTest::tearDown()` does.

### Where things are

- Fixtures: `tests/Fixtures/files` (`sample.pdf`, `sample.docx`; the generator is `generate-fixtures.php`). The image copies the two samples to `database/seeders/fixtures/` for the staging seeder.
- Helpers: `tests/Concerns/InteractsWithDocuments.php` (uploads, zips, temp files cleaned after each test).
- Page tests render against a fixture Vite manifest in a temp dir (`tests/Feature/Pages/PageTestCase.php`), not a real build.
- Test environment: `docker-compose.test.yml` (MySQL, Redis database 15, array cache and session, sync queue, array mailer).

## CI and commit messages

- The subject follows Conventional Commits (`type(scope): summary`). The local `commit-msg` hook checks it and rejects attribution trailers.
- Add ` [skip ci]` at the end of the subject when the change needs no pipeline: `docs(readme): fix typo [skip ci]`. GitHub then starts no `push` or `pull_request` run. It also accepts `[ci skip]`, `[no ci]`, `[skip actions]` and `[actions skip]`. Only the HEAD commit message counts for a push of several commits and for a pull request.
- Never use it for code, configuration, dependencies, Dockerfile or workflow changes. The tests and the image build must run for them.
- Changes that touch only `README*.md`, `decisions/**`, `docs/**`, `AGENTS.md` or `CLAUDE.md` skip `push` and `pull_request` runs on their own (`paths-ignore` in `.github/workflows/ci.yml`), so the marker is not needed there. The nightly run, manual runs and `v*` tags are never skipped.
- A skipped run publishes no `sha-<commit>` image: deploy a release tag or the SHA of the last commit that went through CI. A docs-only pull request reports no CI check; see `decisions/STAGE_08B_DECISIONS.md` for branch protection.
