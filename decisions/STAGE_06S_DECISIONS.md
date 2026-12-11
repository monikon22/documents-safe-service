# Stage 06s: E2E scaffold (draft)

The first release ships without Playwright specs. This stage builds everything around them: configuration, runner image, typed helpers, Make targets and the affected-spec wiring. `tests/e2e/specs/` holds only `.gitkeep`; the specs of contract 3.11 are written in the last stage.

## Implemented functionality

- `playwright.config.ts` (root). `testDir: tests/e2e/specs`, projects `chromium`, `firefox`, `webkit`, `mobile-chromium` (Pixel 7), `baseURL` from `E2E_BASE_URL`, `fullyParallel`, workers from `E2E_WORKERS` (a number, converted, or a percentage; default `50%`), retries 2 when `CI` is set and 0 otherwise, reporters `list` + `html` (`playwright-report/`) + `junit` (`test-results/junit.xml`), `trace`/`video` `retain-on-failure`, `screenshot` `only-on-failure`, output dir `test-results/`, 60 s per test.
- `tests/e2e/support/` (strict TypeScript, no speculative helpers):
  - `files.ts`: absolute paths of `tests/Fixtures/files/*` and MIME types.
  - `api.ts`: `DocumentsApi`. It fetches `/` once for the session cookie and the CSRF meta token, uploads multipart to `/api/documents` (`upload` throws unless 201, `uploadRaw` returns the response for 422/429 assertions), `list(page)`, `remove(id)` (returns the status).
  - `testing.ts`: `TestingApi.expire(id)` and `cleanup()` for the `/_testing` endpoints (no CSRF, no session).
  - `mailpit.ts`: `MailpitClient` with `list`, `search`, `get`, `deleteAll`, `deleteMatching(query)` and `waitForMessage(query)` that polls through `expect.poll` with a deadline, no fixed sleep.
  - `test.ts`: the `test` every spec imports (`test.extend`). Fixtures `documents` (the API plus `uniqueName()` = `<stem>-w<workerIndex>-<random>.<ext>`, `uploadOwn()` and `track()`; the documents it created are deleted after the test, 404 tolerated), `testing`, `mailpit`. Re-exports `expect` and `FIXTURES`.
- `tests/e2e/tsconfig.json` (typecheck of `tests/e2e` and the config) and `npm run typecheck`. `typescript` 7.0.2 and `@types/node` 26.6.12 were added to `package.json` (exact versions, lock regenerated in a container).
- `tests/e2e/Dockerfile` on `mcr.microsoft.com/playwright:v1.66.0-noble` (Node 26.15, git included): `npm ci` layer keyed on `package.json`, `package-lock.json`, `.npmrc`; then `COPY` of `playwright.config.ts`, `scripts/e2e-affected.mjs`, `tests/e2e`, `tests/Fixtures/files`. `tests/e2e/Dockerfile.dockerignore` is an allow list for that context (BuildKit prefers it over the root `.dockerignore`), so the root `.dockerignore` and the app image context did not change apart from `staging-logs`.
- Service `e2e` in `docker-compose.test.yml` (profile `e2e`, image `${E2E_IMAGE:-documents-safe-e2e:local}`, `E2E_BASE_URL=http://documents-app:8000` (was `http://app:8000`, which Chromium upgrades to HTTPS because `.app` is HSTS-preloaded), `E2E_MAILPIT_URL=http://mailpit:8025`, `ipc: host`, `init: true`, waits for healthy `app` and `mailpit`).
- `scripts/run-e2e.sh full|affected` and Make targets:
  - `make test-e2e`: brings staging up (`staging` prerequisite, idempotent), builds the e2e image, waits for the scheduler's first tick, typechecks, runs `playwright test --project=<E2E_PROJECTS> --pass-with-no-tests` in a named container and copies `playwright-report/` and `test-results/` out with `docker cp` (also on failure, exit code preserved).
  - `make test-e2e-affected`: Git runs on the host: base `E2E_BASE_REF` (default `origin/main`, else `main`), head `E2E_HEAD_REF` (default: `HEAD` plus uncommitted and untracked files), merge base, `git diff --name-status`. The list is piped into `node scripts/e2e-affected.mjs --files -` inside the e2e image. `none` ends with a log line and exit 0, `subset` passes the spec paths to Playwright, `full` runs everything. Any Git problem (no base, shallow clone, unknown SHA, `safe.directory`) is `full`, never a skip.
  - `make test` = unit + integration + `test-e2e`. `make ci` = lint, analyse, unit, integration, then `test-e2e-affected` (`E2E_SCOPE=full` for `test-e2e`).
- Selector and map (carry-over from the 06a review): `scripts/ghcr-retention.mjs` is ignored; `tests/e2e/Dockerfile*` and `tests/e2e/tsconfig.json` map to `ALL`; also ignored `docs/**` (orchestrator request), `AGENTS.md`, `CLAUDE.md`, `tests/Concerns/**`, `tests/deploy/**` and `tests/e2e/specs/.gitkeep`. The 06a test "every tracked path is mapped" failed on `AGENTS.md`, `CLAUDE.md`, `tests/Concerns/*` and `tests/deploy/*` (added by later stages), which is why those were added.

## Decisions and rationale

- **The `ONLY_CHANGED` rule degrades to the full suite.** `--only-changed` needs a Git checkout, and the runner image has none (no bind mounts, no history). `run-e2e.sh` therefore does not pass `--base` to the selector, and the selector already turns an only-changed request without a base into `full` with a logged reason. The cost: a change to an E2E page object (outside `support/` and `specs/`) runs all specs. Correct, slower.
- **The selector runs in the e2e image**, which has Node and the map and sees the specs directory for drift detection. The host only does the Git part. A small extension of the selector was needed: `--files` lines may be `<status>\t<path>` (the `git diff --name-status` format). Without it every changed PHP file was logged as "(deleted)" because it does not exist in the image. Plain path lines behave as before; two tests were added (83 selector and retention tests pass).
- **Reports through a named container and `docker cp`**, not `run --rm`, so they are copied after the container ends and also after a failure. A run with zero specs still creates `playwright-report/index.html` and `test-results/junit.xml` (checked).
- **Waiting for the scheduler.** `schedule:work` of a fresh container starts ticking at the next minute boundary, so the outbox relay (every 10 s) can be silent for up to a minute after the stack comes up. The first run of the throwaway spec failed for this reason (the mail arrived about 60 s after the start). `run-e2e.sh` now polls the scheduler log for the first `documents:cleanup` run (deadline 120 s). The specs stage may also want `waitForMessage` timeouts above 30 s for the very first test.
- **`typecheck` runs before Playwright.** With no specs nothing imports `support/`, so a broken helper would otherwise never be noticed. TypeScript 7 (native compiler) was the current release; `skipLibCheck` is on.
- **`CI` is passed into the container** (`CI: ${CI:-}`) instead of being baked into the image, so a local run has no retries and GitHub Actions gets two.
- **Mailpit isolation.** The helpers look messages up by the test's unique file name and never wipe the mailbox; `deleteAll` is for a single-worker run only. `deleteMatching` cleans up one test's mails.
- **No fixed sleeps** anywhere: `expect.poll` with intervals and a deadline in `waitForMessage`, a deadline loop in the scheduler wait.
- **Image id assertion.** Docker Desktop's containerd image store reports the manifest digest as `Image.Id`, the classic store the config digest; the scripts compare `docker image inspect` with `docker inspect <container>.Image`, which agree on both.

## Modified components

New: `playwright.config.ts`, `tests/e2e/{Dockerfile,Dockerfile.dockerignore,tsconfig.json,specs/.gitkeep,support/*}`, `scripts/{run-e2e.sh,verify-staging.sh,collect-staging-logs.sh,audit.sh}`. Changed: `Makefile`, `docker-compose.test.yml`, `package.json`, `package-lock.json`, `scripts/e2e-affected.mjs`, `scripts/tests/e2e-affected.test.mjs`, `tests/e2e/affected-map.json`, `.gitignore`, `.dockerignore` (only `staging-logs`). `verify-staging.sh`, `collect-staging-logs.sh` and `audit.sh` serve the CI job (see Stage 08).

## Validation

All commands ran with `STAGING_PROJECT=documents-safe-s08 IMAGE_TAG=s08 TEST_IMAGE=documents-safe-dev:s08 STAGING_HTTP_PORT=18080 MAILPIT_UI_PORT=18025 RABBITMQ_UI_PORT=25672 E2E_IMAGE=documents-safe-e2e:s08` through `wsl -d Debian -- bash -lc 'cd ... && make <target>'`.

| Check | Result |
|---|---|
| `make test-e2e` (fresh stack, 0 specs) | exit 0, typecheck ok, `--pass-with-no-tests`, `playwright-report/index.html` and `test-results/junit.xml` copied (about 2.5 min with the first build and image pull) |
| Deliberate type error in a helper | `npm run typecheck` reports TS2322 (checked in the image, file removed) |
| `E2E_BASE_REF=de8be21 E2E_HEAD_REF=56bd4aa make test-e2e-affected` (README and `decisions/**` only) | `mode: none`, "no E2E run needed", exit 0 |
| Blade change (`resources/views/documents/index.blade.php`, working tree, base `HEAD`) | the map selects navigation, documents-list, documents-delete, expiration and responsive, but with no spec files the drift rule makes it `full`; the reasons list "missing on disk (map drift)" |
| Range `cdbace9~1..cdbace9` (`composer.json`, `composer.lock`, `docker/**`, `scripts/*.sh`) | `mode: full`, reasons list `composer.json` and `composer.lock` |
| Default base (`origin/main`) | merge base `82716c2`, `full` (workflow and script changes) |
| Changed spec only (throwaway untracked spec, base `HEAD`) | `mode: subset`, Playwright got `tests/e2e/specs/tmp-smoke.spec.ts`, 1 passed |
| `node --test scripts/tests/` in `node:26.15.0-alpine`, `TRACKED_FILES` set | 83 tests, 83 pass (62 selector + 2 new + 19 retention) |
| `make ci` | exit 0 in 2 min 2 s (warm): lint 109 files, PHPStan no errors, unit 88 passed, `OK (130 tests, 718 assertions)` integration, affected E2E (full, 0 specs) |

Throwaway spec (never committed, deleted): upload PDF with a unique name, list, upload and delete a DOCX (204, then 404), upload `plain.txt` (422), `expire`, list without it, `cleanup`, `waitForMessage` by file name, `deleteMatching`. It passed on chromium and then on chromium, firefox, webkit and mobile-chromium together (4 passed, 15 s, 8 workers): a real "Document deleted: ..." mail reached Mailpit through the outbox, RabbitMQ and the consumer. The one failure mentioned above came from the scheduler start, fixed in `7fbe5e2`.

## Commits

- `e98e951` test(e2e): add playwright configuration and runner image
- `988f4dd` test(e2e): add support helpers for api, testing endpoints and mailpit
- `9e76acd` test(e2e): map the e2e scaffold and read git status lines in the selector
- `93b7d36` build(make): add e2e targets
- `7fbe5e2` fix(e2e): wait for the scheduler to tick and allow 60 s per test
- docs(stage-06s): this file

## Known limitations

- No specs exist, so the helpers are only covered by the throwaway run described above and by the typecheck.
- Any selection that names a spec that is not on disk falls back to `full` (drift rule) until the specs exist.
- `UPLOAD_RATE_LIMIT_PER_MINUTE=30` per IP: all workers call from the one e2e container, so a heavy upload suite on 8 workers can hit 429. The specs stage has to raise the staging limit or budget uploads (the limit test itself needs the default).
- Page-object edits run the full suite (see decisions).
- The e2e image is large (Playwright base plus node_modules, 3.8 GB unpacked locally); its first pull and build take minutes.
- A fresh stack adds up to about a minute of waiting for the scheduler before the specs start.

## Orchestrator review

Reviewed `.github/workflows/ci.yml`: workflow-level `permissions: contents: read`; `publish` is the only job with `packages: write`, runs only on `push` to `main`/`v*` tags after `quality`, `unit`, `integration`, `assets`, `build` and `staging-e2e`, so pull requests (including forks) never reach a write token; per-job cancellation for superseded push/PR runs, never for `publish` (own per-ref group, `cancel-in-progress: false`); the app image is built once, saved as a tarball, loaded by `staging-e2e` (`make staging-verify` checks the running image id) and pushed unchanged by `publish`; the second build in `staging-e2e` is only the Playwright runner image (scope `e2e`). Actions are pinned by commit SHA.

Re-executed by the orchestrator on `main`: `rhysd/actionlint:1.7.12` → exit 0; `node --test scripts/tests/` (with `TRACKED_FILES`) → 83/83; `make ci` → exit 0 in 192 s (Pint 109 files, PHPStan no errors, Unit 88 passed, Feature+Integration OK 130 tests / 719 assertions, E2E affected step with 0 specs).

Process note: a push to `origin/main` at 18:55:05 (commit `be7d02a`) was not made by the orchestrator; the Stage 08 agent states it ran no remote-writing command. The source remains unidentified; no harm (the pushed commit was the orchestrator's own docs commit).
