# Final review — first release

Reviewer: orchestrator (Claude Opus 5.5), with an independent read-only requirements audit by a separate Sonnet agent and a final consultation of the advisor (Claude Fable 5.2).
Scope: `decisions/MAIN_PROMPT.md`, with the owner's requirement changes recorded in [`IMPLEMENTATION_PLAN.md`](IMPLEMENTATION_PLAN.md):

- Nginx removed; FrankenPHP/Caddy is the only HTTP server and Traefik routes to `app`.
- The first release ships **without Playwright E2E specs**; the E2E scaffold is in place and the specs are the last stage (`06` in the plan).
- Documentation-only changes skip CI (`paths-ignore`, `[skip ci]`).

## 1. Verdict

The first release meets the original assignment and the extended requirements of `MAIN_PROMPT.md`, except for the explicitly deferred E2E specs. No blocking issues remain. The deviations and limitations below are deliberate and documented in both READMEs.

## 2. Requirement coverage (by MAIN_PROMPT section)

| Section | Status | Evidence |
|---|---|---|
| 2 Stack and versions | OK | PHP 8.6 (Predis: phpredis does not build on 8.6), Laravel 13.46, Octane 2.27 + FrankenPHP 1.14.1, MySQL 9.7.4, Redis 8.12.2, RabbitMQ 4.4.1, Mailpit 1.35.0, Vite 8, Bootstrap 5.3.9, jQuery 4.1.0, Playwright 1.66.0; lockfiles committed (plan section 2, `STAGE_01`). |
| 3.1 Upload | OK | `StoreDocumentRequest` + `DocumentInspector` (magic bytes, `finfo`, PDF structure, DOCX inspection without extraction), exact byte limit from `UPLOAD_MAX_BYTES`, ULID internal names, private disk, metadata in MySQL, jQuery AJAX with progress (`STAGE_03`, `STAGE_05`). |
| 3.2 Management page | OK | `/documents`: pagination, human size, dates, live countdown, Bootstrap modal confirmation, async delete, loading/empty/error states (`STAGE_05`). |
| 3.3 Expiration | OK | `FILE_RETENTION_SECONDS`, `active()` scope hides expired files immediately, `documents:cleanup` every minute in bounded batches within a time budget, overlap and concurrency protection, missing files tolerated, reconciliation (`STAGE_03`, `STAGE_03B`). |
| 3.4 RabbitMQ notifications | OK | Transactional outbox, relay with publisher confirms, durable queues, persistent messages, retries 10/30/60/120 s, DLQ `notifications.failed`, idempotent consumer, graceful SIGTERM; HTTP never touches RabbitMQ/SMTP (`STAGE_04`). |
| 4 Architecture, Octane | OK | Thin controllers, Form Request, services, commands, Mailable, `env()` only in `config/`, no request state in singletons, `/up` + `/health`, trusted proxies. |
| 5 Docker | OK | One Dockerfile, one app image built once, `internal-dbs` profile with `required: false` dependencies, named volumes, non-root, `cap_drop: ALL`, BuildKit cache mounts, separate `vendor-dev` layer (`STAGE_02`, `STAGE_03B`). |
| 6 HTTP server and assets | OK (Nginx removed) | Caddy serves `/build/*` with `public, max-age=31536000, immutable`, HTML/JSON not immutable, compression, body limit, dotfiles/PHP denied, CSP; shared asset volume keeps the last N releases (`STAGE_02`, final review fixes). |
| 7 Traefik | OK | Overrides for HTTP, TLS and ACME; external network only when enabled (`STAGE_07`). |
| 8 Staging | OK | Self-contained stack with Mailpit, one-shot `init` (migrate + idempotent seeder), real fixture files. |
| 9 Env, Makefile, deployment | OK | `.env.example`, `.env.staging`, APP_KEY in a git-ignored companion file, all 25 required Make targets, `docker rollout` zero-downtime deploy with drain hook, rollback by immutable tags, smoke test under traffic (`STAGE_07`). |
| 10.1–10.2 Unit and integration tests | OK | 88 unit tests, 131 feature/integration tests on real MySQL, Redis and RabbitMQ, run in parallel (paratest, per-process databases). |
| 10.3 Playwright E2E | **Deferred by the owner** | Scaffold only: `playwright.config.ts`, runner image, support helpers, `make test-e2e`, CI job. |
| 10.4 Affected E2E selection | OK | `scripts/e2e-affected.mjs` + `tests/e2e/affected-map.json`, fallbacks to the full suite, 83 self-tests. |
| 11 GitHub Actions | OK | CI (push, PR, nightly 02:00 UTC, dispatch), per-job cancellation that never cancels publishing, least-privilege permissions, GHA cache scopes, tested image published unchanged, nightly audits + Trivy, retention workflow with dry-run (`STAGE_08`, `STAGE_08A`, `STAGE_08B`). |
| 12 Security and reliability | OK | See section 4. |
| 13 Documentation | OK | `README.md` / `README.ru.md` (Russian written first), Mermaid diagrams, demo GIF, `AGENTS.md`, [`PROMPTS_AND_REASONING`](PROMPTS_AND_REASONING.md). |

## 3. Validation executed

Local (Windows 11 + WSL Debian, Docker Desktop 29.4.3, 8 GB):

| Check | Commit | Result |
|---|---|---|
| `make ci` (Pint, PHPStan, unit, integration, E2E typecheck/affected step) | `abdf74d` | exit 0 in 133 s; Pint 109 files, PHPStan no errors, Unit 88 passed (178 assertions), Feature+Integration OK (131 tests, 728 assertions) |
| `make smoke-rollout` (local Traefik, continuous traffic) | `1671d22` | Scenario 1: 4273 requests, 0 failed, no 502/503/504, 380/380 uploads 201 (12 slow uploads in flight during the switch). Scenario 2 (never-healthy image): `deploy.sh` exit 9, old release kept serving, 2705 requests, 0 failed |
| Headless browser check with CSP (Chromium full flow; Firefox and WebKit page loads) | `abdf74d` | no console errors, no CSP violations (`FINAL_REVIEW_FIXES.md`) |
| `make audit` | `84b0b9e` | composer: no advisories; `npm audit --omit=dev`: 0 vulnerabilities |
| `actionlint` 1.7.12 | `abdf74d` | exit 0 |
| Manual check in the browser (demo GIF) | `56bd4aa` | upload → list → modal delete → email in Mailpit |

GitHub Actions (`monikon22/documents-safe-service`):

| Run | Commit | Result |
|---|---|---|
| 48836492350 | `a6fcfa0` | failed at `make staging`: Compose 2.38.2 on the runner rejects `--wait` for services without a health check → fixed in `060ffac` |
| 48840754920 | `dae7396` | all jobs green, image published; `ghcr.io/monikon22/documents-safe-service-app:latest` pullable anonymously, labels match the commit |
| docs-only push `1671d22` | — | no run started (`paths-ignore` works) |

## 4. Review findings and resolutions (whole project)

| Finding | Resolution |
|---|---|
| MySQL root password reached application containers | `MYSQL_RANDOM_ROOT_PASSWORD`, variable removed (`63baa4c`) |
| Cleanup handled one batch per minute | bounded batches within a time budget (`5764b37`) |
| `laravel-queue-rabbitmq` 15.0.2 consumer crashes on Laravel 13.46 | adapted consumer loop with documented removal condition (`STAGE_04`) |
| Tests slow through bind mounts / serial | baked sources, dependency layer, build once, paratest: warm `make ci` 72 → 42–47 s (before E2E was added to `make ci`) |
| `--wait` failed on GitHub runner | process-alive health checks for scheduler and queue-worker (`060ffac`) |
| `.env.example` pointed at a non-existent image | `a69d996` |
| npm audit audited nothing | runtime libraries moved to `dependencies` (`2053814`) |
| No secure session cookie behind TLS | `SESSION_SECURE_COOKIE` (`1776ad7`) |
| No CSP, deletions not throttled | CSP in Caddy, `throttle:deletions` (`84b0b9e`) |
| E2E base URL `http://app:8000` blocked by Chromium HSTS preload of `.app` | alias `documents-app` in staging (`abdf74d`) |

## 5. Known limitations and deliberate trade-offs

- E2E specs are not written yet (owner decision). Checklist for that stage in the plan: remove `--pass-with-no-tests`, give `only_changed` a real Git context or drop it, leave rate-limit headroom for parallel uploads.
- Not verified on real infrastructure: TLS/ACME routing through a real Traefik, `deploy.sh` pulling from GHCR, a complete `rollback.sh` run, external MySQL/Redis, the nightly workflow, a `v*` tag publish and the retention workflow against real packages.
- Delivery is at-least-once: a crash between sending the email and recording it can duplicate the email.
- Soft-deleted documents and published outbox rows are kept (no pruning).
- CI on `push` runs for `main` and `v*` tags only; feature branches are covered through pull requests.
- The retention workflow is dry-run until `GHCR_RETENTION_DRY_RUN=false`; `sha-*` tags beyond the newest N are not protected unless they match the protected regex.
- `TRUSTED_PROXIES` defaults to private ranges; operators should narrow it to the Traefik network.
- Process notes: some commits have inaccurate messages or do not pass static analysis on their own (documented in the stage files, history not rewritten); one push at 18:55 on 2026-12-11 (`be7d02a`, a docs commit) was not made by the orchestrator and its source could not be identified.

## 6. Git state

Branch `main` only (agent worktrees and branches removed after merging). Conventional Commits enforced by the local `commit-msg` hook, no attribution trailers, no rewritten history. The working tree is clean after the final review commit; the final push is recorded in the plan.
