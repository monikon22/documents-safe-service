# Stage 09: Documentation (draft)

## Implemented functionality

- `README.ru.md` (the primary text) and `README.md` (an English translation of it). Same section order, same explicit `<a id>` anchors, same tables, Mermaid diagrams and SYNC markers. Language-switch links are at the top of both files.
- All 26 topics of MAIN_PROMPT section 13, plus the make-target table and variable overrides (9.3), the staging `docker compose` command with `make staging-key` first (9.2), the concrete MySQL tag (5.2) and the nightly time (11.1, in a SYNC block).
- Two Mermaid diagrams: architecture flowchart and the deletion notification sequence.

## Decisions and rationale

- **Russian first, English translated** (owner instruction): `README.ru.md` was written with the `human-writing` skill, the English file follows it.
- **Outside SYNC blocks everything exists today.** A throwaway script (not committed) stripped the SYNC blocks and checked every `make <target>` against the Makefile and every `scripts/`, `docker/`, `.github/` path against the tree. It also compared heading levels, anchor ids, code fence languages, table separators and SYNC markers between the two files (identical, 141 entries) and checked that markers are balanced and not nested (20 pairs in each file).
- **Code wins over the plan** where they differ: asset manifest records are `<revision>-<digest>.json`; PHP gets +1 MiB and `post_max_size` and Caddy +2 MiB; the cleanup mutex is `withoutOverlapping(10)`; GHCR retention is weekly, dry-run until `GHCR_RETENTION_DRY_RUN=false`, and tags beyond the newest N are removed only when also older than 30 days; `make test` has no E2E.
- The selector is described outside SYNC because the script and map exist. The README says that every real run ends in `full` until the spec files exist.
- The architecture diagram mixes Traefik (stage 07) and the relay (stage 04); it sits in a single `stage-04` block and must be checked against stage 07 as well.
- Env files and `$`: the README repeats the `.env.example` rule (avoid `$`) and does not recommend `$$`, which nobody verified.

## Open SYNC blocks (from `grep`, same in both files)

| Stage | Anchor | Content |
|---|---|---|
| stage-03b | `lifecycle` | cleanup batch throughput (one batch per minute today) |
| stage-03b | `tests` | parallel tests, timings (refers to `decisions/STAGE_03B_DECISIONS.md`) |
| stage-03b | `limitations` | cleanup backlog bullet |
| stage-04 | `architecture` | architecture diagram (also needs stage 07) |
| stage-04 | `notifications` | whole section: relay, confirms, consumer command, retries, DLQ, idempotency, sequence diagram |
| stage-04 | `mailpit` | end-to-end notification check |
| stage-04 | `troubleshooting` | "no emails arrive" |
| stage-04 | `limitations` | at-least-once and delay bullet |
| stage-06 | `make-targets` | `make test-e2e`, `make test-e2e-affected` |
| stage-06 | `tests` | Playwright suite description |
| stage-07 | `production` | production installation, `make install-rollout`, `make production` |
| stage-07 | `make-targets` | production targets, `install-rollout`, `smoke-rollout` |
| stage-07 | `traefik` | override files, labels, drain |
| stage-07 | `tls` | three TLS modes, `OCTANE_HTTPS` |
| stage-07 | `updating` | deploy, rollback, schema rules, smoke test |
| stage-07 | `limitations` | rollback and plugin bullets |
| stage-08 | `ci` | whole CI/CD section |
| stage-08 | `ghcr` | publication, tags, label verification |
| stage-08 | `limitations` | "workflows never ran on GitHub" bullet |

## Validation

Only the static checks above were run. No Docker stack, make target or workflow was executed for this stage, and Mermaid diagrams were not rendered.

Commands not executed here but copied from stage drafts: the selector self-test (`docker run ... node --test scripts/tests/`, from STAGE_06A), the `e2e-affected.mjs --files -` example, the raw `docker compose ... up -d --build --wait` staging command (the header of `docker-compose.staging.yml` plus `--wait`), and the `gh workflow run ghcr-retention.yml` sequence (from STAGE_08A).

## Commits

See `git log` on the branch: `docs(readme): add russian readme`, `docs(readme): add english translation of the readme`, `docs(stage-09): add decisions draft`.

## Known limitations

- The Windows WSL example uses a generic path, not tested on this machine.
- Windows Git Bash and PowerShell users cannot run the `docker run -v "$PWD:/app"` examples directly; they need WSL.
- Numbers (test counts, timings) are deliberately absent until the stages that produce them are merged.

## Orchestrator review

Draft accepted: Russian written first and translated to English, natural prose, structurally identical files, 20 balanced SYNC blocks per file. Merged in `37fc48c`. Open SYNC blocks are closed by Stage 09f.

## Final sync (09f)

All 19 open SYNC blocks and the intro paragraph that explained them are gone from both READMEs (`grep -c SYNC` gives 0 in each file). The Russian text was written first with the `human-writing` skill and the English file translates the changed parts. Both files keep the same 26 sections, anchors, tables and diagrams.

### What changed

- **Notifications.** The step list, the guarantees and the sequence diagram now describe the real path: relay every 10 s with publisher confirms (`ConfirmingRabbitMQQueue`), durable `notifications` and `notifications.failed`, `queue-worker` (`rabbitmq:consume`), retries 10/30/60/120 s, `failed_jobs`, idempotency by `event_id`, at-least-once with possible duplicates, broker outage (HTTP unaffected, events wait in the outbox). The library consumer bug with Laravel 13.46 and `App\Queue\RabbitMQConsumer` are a stated limitation. The diagram lost the `worker --> files` edge (the job does not touch files).
- **Tests.** Parallel runs (paratest, `TEST_PROCESSES`, default 2, per-process databases, no bind mounts), the Stage 03b timings with the note that they predate the E2E step in `make ci`, a link to `AGENTS.md`. E2E: the scaffold is listed and the deferred specs are stated plainly, with no E2E coverage claimed.
- **Production.** `make production`, `make production-deploy TAG=...`, `make production-rollback TAG=...`, `make install-rollout`, `make smoke-rollout`, the 10 steps and exit codes of `deploy.sh`, the docker-rollout drain mechanism, the smoke results (3200 + 2390 requests, 0 failures) and the list of what was not verified.
- **Traefik and TLS.** Override files per mode (a table in the TLS section, selected by `scripts/compose.sh`, not by the Makefile), the Traefik health rule, and the owner's Nginx advice from `PROMPTS_AND_REASONING.ru.md` section 6 without any config snippet (nobody tested one).
- **CI/CD and GHCR.** Job graph, image built once, tested and published unchanged, tags, the nightly run, runs 48836492350 (failed on the Compose 2.38.2 health check) and 48840754920 (green), the public pull of `latest`, the skip-CI rules from Stage 08b, and the Stage 08A retention link.
- **Outside the SYNC blocks:** PHPUnit 13.5 and Paratest 7.31 in the stack table; the make table merged into one table with the new targets (`staging-verify`, `staging-collect-logs`, `production-key`, `audit`) and the changed meaning of `make test` and `make ci`; `outbox:relay` in the `scheduler` row; `CLEANUP_TIME_BUDGET_SECONDS`, `RABBITMQ_CONNECTION_TIMEOUT` and `MAIL_TIMEOUT` in the env tables; the `none` mode of the E2E selector for documentation-only changes; the process-only health checks of `scheduler` and `queue-worker`.

### Decisions

- **Tags in examples.** `deploy.sh` pulls the tag exactly as given, and the registry holds `sha-<full SHA>`, the branch name, `X.Y.Z` (no `v`) and `latest`. The README therefore shows `sha-<full SHA>` or `1.2.3`, and `TAG=` (the Makefile also accepts `IMAGE_TAG`). `v1.2.3` would pass the label check but fail the pull.
- **`APP_IMAGE`.** `.env.example` first held a placeholder that did not match the published image name; the README told the reader to set `ghcr.io/monikon22/documents-safe-service-app`. Fixed in the final review (`decisions/FINAL_REVIEW_FIXES.md`): the template now uses `ghcr.io/OWNER/documents-safe-service-app`.
- **CI claims are limited to the evidence.** Only a push run is recorded as green on GitHub. The nightly schedule, a `v*` tag push, the observed skip of a documentation-only push and a real (non dry-run) retention run are not in any decisions file, so the README lists them as not part of the check. The skip rules are described from the GitHub documentation; the push that carries these README commits is their first live test.
- **One merged make table** instead of three tables with SYNC markers, in both files.
- **No Nginx configuration** is given: the owner's advice is untested.

### Verification

Run on the final files:

| Check | Result |
|---|---|
| `grep -c SYNC README.md README.ru.md` | 0 and 0 |
| every `make <target>` inside backticks or code fences against `make help` (WSL Debian, 34 targets) | 34 distinct targets used, none missing, in both files |
| every `scripts/`, `docker/`, `.github/`, `tests/`, `decisions/`, `docs/`, `config/`, `app/`, `docker-compose*.yml`, `AGENTS.md`, `playwright.config.ts` path and every relative link | 36 paths, all exist, in both files |
| structure of the two files (headings, anchors, table separators and row widths, list items, internal links, fence languages, `bash` code) | identical; the only difference is the translated image alt text |
| em dashes | none in either file; each paragraph and list item is within the one-dash limit |

Not done: Mermaid diagrams were not rendered, and no Docker stack, make target or workflow was run for this stage (documentation only). The numbers in the README come from the decisions files, not from new measurements.
