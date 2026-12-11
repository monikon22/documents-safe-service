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
