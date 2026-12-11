# Stage 08: GitHub Actions CI/CD (draft)

Retention (`ghcr-retention.yml`) is Stage 08a and was not touched. The E2E scaffold the pipeline calls is described in `STAGE_06S_DECISIONS.md`.

## Implemented functionality

`.github/workflows/ci.yml` plus the composite action `.github/actions/dev-image/action.yml` (Buildx setup and the `dev` image build with the `dev` cache scope, used by the test jobs).

Triggers: `push` (branch `main` and tags `v*`), `pull_request`, `schedule` (`0 2 * * *`, nightly 02:00 UTC), `workflow_dispatch` (inputs `e2e_scope` full|affected, `browsers` default `chromium,firefox,webkit`).

### Job graph

```
quality (make lint, make analyse) ──┐
unit (make test-unit) ──────────────┤
integration (make test-integration) ┤
assets (npm ci, npm run build,      ├──> publish   (push only: main, v* tags)
        typecheck)                  │
build (dev cache + app image) ──┬───┤
                                ├──> staging-e2e (needs build)
                                └──> security    (schedule and workflow_dispatch, needs build; not in publish's needs)
```

`quality`, `unit`, `integration`, `assets` and `build` start together. Every job checks out with `fetch-depth: 0`, `persist-credentials: false`.

| Job | What it runs |
|---|---|
| `quality` | `dev-image` action, `make lint`, `make analyse` (`SKIP_BUILD=1`, `TEST_IMAGE=documents-safe-dev:ci` at workflow level, so Make reuses the image) |
| `unit` | `make test-unit` |
| `integration` | `make test-integration`, then `make staging-destroy` |
| `assets` | `setup-node` 26.15.0 with the npm cache, `npm ci`, `npm run build`, checks `public/build/manifest.json`, `npm run typecheck` (the only host-side install) |
| `build` | `dev-image` with `cache-to` (scope `dev`), then the `app` target built once with `APP_REVISION=<full SHA>` and `APP_VERSION` = semver of a `v*` tag, else `sha-<SHA>`; GHA cache scope `app` (read and write); output `type=docker` tarball, `provenance: false`, `sbom: false`; the tarball is loaded once to record `docker image inspect .Id` as the job output `image_id`, then uploaded as artifact `app-image` (1 day) |
| `staging-e2e` | downloads and loads the artifact and checks id and revision label, builds the e2e image (scope `e2e`), `make staging` with `IMAGE_TAG=ci STAGING_NO_BUILD=1`, `make staging-verify` (including `EXPECT_APP_IMAGE_ID`), then `make test-e2e-affected` on push and pull request (chromium) or `make test-e2e` on schedule and manual `full` runs (browsers from the input, nightly chromium, firefox, webkit). Always: `make staging-collect-logs`, artifacts `playwright` (report, traces, screenshots, videos, junit) and `staging-logs`, `make staging-destroy` |
| `security` | `make audit` (composer audit, npm audit), the image loaded from the artifact, `aquasecurity/trivy-action` (HIGH,CRITICAL, unfixed ignored, exit code 1) |
| `publish` | needs quality, unit, integration, assets, build, staging-e2e; `if: push`; the only job with `packages: write`; loads the artifact, checks the id, logs in with `GITHUB_TOKEN`, pushes the tags below |

### Image flow: built once, tested, published

1. `build` builds `app` once (labels `revision` = full SHA, `version` = `sha-<SHA>` or the semver) and uploads the tarball. Only the artifact moves between jobs; nothing is pushed before the tests pass.
2. `staging-e2e` loads that tarball (`documents-safe-app:ci`), asserts its id equals the one `build` recorded, starts staging with `STAGING_NO_BUILD=1` (`staging-build` is skipped, `up --no-build` fails if the image is missing), and `make staging-verify` asserts that `app`, `scheduler`, `queue-worker` and `init` run exactly that id. All app services share the image.
3. `publish` loads the same tarball, checks the id again and runs `docker tag` and `docker push`. The pushed image is therefore the tested one, not a rebuild. Tags (`docker/metadata-action`, `latest=false` flavor): `sha-<full commit SHA>`, branch name, `<semver>` for `v*` tags, `latest` only on the default branch. Image name `ghcr.io/<owner lowercase>/<repository lowercase>-app`, i.e. `ghcr.io/monikon22/documents-safe-service-app` (same derivation as the retention script). An existing `sha-` tag is never overwritten.

Deploy rule (Stage 07): the label `version` is `sha-<SHA>` or the semver, `revision` the full SHA, so `TAG=sha-<SHA>`, `TAG=1.2.3` and `TAG=v1.2.3` all pass `release_matches`. Checked locally: a build with those build arguments gives `version=sha-cbc5400c... revision=cbc5400c...`.

## Decisions and rationale

- **Artifact, not a temporary registry tag.** A temporary push needs `packages: write` before the tests pass and cannot work for pull requests from forks. The artifact path needs no registry credentials in test jobs and keeps "tested image = published image" provable by id.
- **No provenance or SBOM attestation.** A tarball pushed with `docker push` is a plain manifest, so GHCR gets no attestation manifests or referrer tags. This satisfies the 08a rule (attestations stay inside an image index, none outside it) by not producing any; the cost is that no SLSA provenance is published. Adding it later means pushing from buildx instead of from the tarball.
- **Concurrency per job.** A workflow-level group with `cancel-in-progress` would also cancel a running publish. Each job except `publish` has its own group (`ci-<job>-<PR number or ref>`, cancel true for `push` and `pull_request`; scheduled and manual runs use the run id and are never cancelled). `publish` uses `ghcr-publish-<ref>` with `cancel-in-progress: false`: a running publication is never stopped. A group holds one running and one pending job, so a single shared group would let a newer `main` publish cancel a queued `v*` tag publish; per ref, only a second push to the same branch can replace a pending publish of that branch. A `main` run and a tag run of the same commit can overlap and race on the `sha-` existence check; the later push can then move `sha-<SHA>` to its own, separately built image of the same commit.
- **Push only on `main` and `v*` tags.** A branch with an open pull request would otherwise run twice (push and pull_request). Branches without a pull request get no CI until one opens.
- **`publish` runs on `push` only.** A scheduled or manual run rebuilds a commit that a push has already published; a rebuild is not bit-identical, so it would give `sha-<SHA>` a second digest. Pull requests never reach the job and the `packages: write` permission exists on that job only. Manual runs on other branches therefore do not publish.
- **`security` is outside the publish gate.** New advisories can turn the nightly red without any change of ours; an unrelated release must not be blocked. It fails the nightly run instead.
- **Affected selection in CI.** Pull request: base `origin/<base_ref>`; push: `github.event.before`; manual `affected`: `origin/main` with `E2E_EVENT=push` (the selector otherwise forces `full` for `workflow_dispatch`). An unknown base (new branch, all-zero SHA, force push) gives the full suite. Schedule always runs the full suite.
- **Expressions never reach shell code.** `inputs.*`, `github.base_ref`, ref names and the event name go through `env:`; the browsers value is validated against `^[a-z,-]+$`. The image name is lowercased in the shell.
- **Caching.** BuildKit GHA cache with scopes `dev` (written by `build`, read by the test jobs), `app` (build job) and `e2e` (staging job). Composer and npm dependencies live in image layers keyed on the lock files (`vendor-dev`, `vendor`, `assets`, the e2e `npm ci`); the `assets` job uses the `setup-node` npm cache. Layers after `ARG APP_REVISION` in the Dockerfile are rebuilt on every commit (the `app` stage declares it before the `COPY`s, a Stage 02 choice); dependency layers are not.
- **Log secrets.** `scripts/collect-staging-logs.sh` replaces the values of all `*PASSWORD*`, `*SECRET*`, `*TOKEN*`, `*KEY*` variables of the env files (longer than 7 characters) and common patterns (`Authorization`, `APP_KEY`, `base64:...`, `password=...`) with `***`. It never prints a container environment. The check against the staging env file found zero occurrences of the DB password and redacted the generated MySQL root password in the log.
- **Staging equals local staging.** The job runs the same Make targets and the same compose files; `make staging` is not different in CI except for `STAGING_NO_BUILD=1`.

### Pinned actions

Tag to commit SHA resolved with `gh api repos/<r>/releases/latest` and `git ls-remote --tags` (the peeled `^{}` entry where the tag is annotated), 2026-12-11. The first two repeat the 08a pins.

| Action | Tag | Commit |
|---|---|---|
| `actions/checkout` | v7.0.1 | `3d3c42e5aac5ba805825da76410c181273ba90b1` |
| `actions/setup-node` | v7.2.0 | `8fccf151e3ba8038c300f83b40c8fd1e94f9c5ce` |
| `actions/upload-artifact` | v7.0.2 | `cf430e030ddbb5b0abf93d22962f4752f3646cd9` |
| `actions/download-artifact` | v8.0.2 | `9000827ccba6bdab643e8b6fd33ac0654aef8333` |
| `docker/setup-buildx-action` | v4.4.1 | `f87e5991a6d7451dcb8d9637bfbc97413f497069` |
| `docker/build-push-action` | v7.4.0 | `c3c9e263c25d99ce0380d002d59b67737d91b0dc` |
| `docker/login-action` | v4.8.0 | `8aa5831fb8d48d8f76594c7ddde61ae58019f550` |
| `docker/metadata-action` | v6.2.0 | `dc802804100637a589fabce1cb79ff13a1411302` |
| `aquasecurity/trivy-action` | v0.36.0 | `ed142fd0673e97e23eac54620cfb913e5ce36c25` (it installs Trivy v0.70.0 by default) |

Only the Trivy action's inputs were read from its `action.yaml`; the other actions are used with the documented inputs (`context`, `target`, `build-args`, `load`, `outputs`, `cache-from`, `cache-to`, `provenance`, `sbom`, `tags`, `images`, `flavor`).

## Modified components

New: `.github/workflows/ci.yml`, `.github/actions/dev-image/action.yml`. The Makefile targets, scripts and compose service it relies on are from Stage 06s (`staging-verify`, `staging-collect-logs`, `audit`, `test-e2e`, `test-e2e-affected`, `STAGING_NO_BUILD`). `ghcr-retention.yml` unchanged.

## Validation

Workflows cannot run here (the repository exists on GitHub now, but pushing and running them is the orchestrator's decision).

```
MSYS_NO_PATHCONV=1 docker run --rm -v "D:/Projects/Intellij Idea/documents-safe-service:/repo" -w /repo rhysd/actionlint:1.7.12 -color
# exit 0 (ci.yml, ghcr-retention.yml, the composite action; shellcheck of every run step included)
```

Make targets and commands the workflow calls, each executed locally (project `documents-safe-s08`, own ports; results in `STAGE_06S_DECISIONS.md`):

| Workflow step | Local run |
|---|---|
| `make lint`, `make analyse`, `make test-unit`, `make test-integration` | inside `make ci`: exit 0 in 2 min 2 s (130 PHPUnit tests in the integration step, 88 unit) |
| `npm ci`, `npm run build`, manifest check, `npm run typecheck` | in a `node:26.15.0-alpine` container (files streamed through `tar`, no bind mount): ok |
| `docker buildx build --target app ... --output type=docker,dest=` with the CI build arguments, `docker load` | tarball 258 MB, labels `version=sha-<SHA> revision=<SHA>` |
| `make staging` with `IMAGE_TAG=ci STAGING_NO_BUILD=1` on the loaded image | no build, stack healthy |
| `make staging-verify` with `EXPECT_APP_IMAGE_ID` | 16 checks ok: services, `init` exited 0, 4 of 4 migrations, 2 of 2 seed rows, `/health` ok, `/up`, all four PHP services run the loaded image; a wrong id fails with exit 1 |
| `make test-e2e`, `make test-e2e-affected` | pass with 0 specs; with the throwaway spec on all four projects; selection cases in the 06s file |
| `make staging-collect-logs` | eight service logs and `ps.txt`, no password value found |
| `make audit` | composer: no advisories; npm audit `--omit=dev`: 0 vulnerabilities |
| `make staging-destroy` | run at the end of the stage |
| `make test` | not run (its parts are: unit and integration inside `make ci`, `make test-e2e` separately); `make ci` and `make test` leave the full staging stack running, like `make staging` |
| `E2E_BASE_REF=<all-zero SHA>` (a tag push, new branch) | not run end to end; the unresolvable-base path is the same code as the "no base" fallback (`git rev-parse --verify` fails, full suite) |

Not executable locally: the GitHub cache backend, `upload-artifact`/`download-artifact`, GHCR login and push, `metadata-action` output, the Trivy scan, concurrency groups and the real `github.event.before`/`base_ref` values.

### Watch on the first run

- Runner disk: the 258 MB tarball is loaded next to the builder copy, the app image, MySQL and the 3.8 GB e2e image.
- `up --wait` with the exited `init` container on the runner's Compose version (it works with Compose 5.1 locally).
- Cache scopes: the first run builds `dev`, `app` and `e2e` cold.

### Verify after the first push

```
gh workflow run ci.yml -f e2e_scope=full -f browsers=chromium,firefox,webkit   # manual run on the pushed ref
gh run watch                                   # pick the run, follow the jobs
gh run view --log-failed                       # only if a job failed
gh run download <run-id> -n playwright -n staging-logs
gh api /users/monikon22/packages/container/documents-safe-service-app/versions --jq '.[].metadata.container.tags'   # after the first push to main: sha-<SHA>, main, latest
```

A push to `main` runs the push path (affected E2E, publish). The first publish creates the package as private; set its visibility and the repository access (Admin role for the repository) in the package settings so the retention workflow can manage it (see 08a). Then `gh workflow run ghcr-retention.yml -f dry_run=true`.

## Commits

- `13f7ff5` ci: add ci pipeline with quality, tests, image build and e2e
- `7dd9c11` ci: add nightly security audits
- `cbc5400` ci: publish tested images to ghcr
- docs(stage-08): this file (Stage 06s commits are listed in `STAGE_06S_DECISIONS.md`)

## Known limitations

- Never executed on GitHub. The input names of the Docker actions are the documented ones, not read from their `action.yml` files; a typo would show up in the first run.
- Because no specs exist, every affected run ends in the full suite with 0 tests on the first release; the pipeline cost is the image build, stack start and the 60 s scheduler wait.
- A superseded `main` push cancels the test jobs of the older run, so not every `main` commit gets a `sha-` image; a commit is published only when its whole run finishes.
- Two runs on `main` and a tag can publish in either order; `latest` follows the publication order, not commit order.
- The published image has no provenance or SBOM (see decisions). Trivy ignores unfixed findings and checks HIGH and CRITICAL only.
- The 1 day artifact holds a 258 MB tarball for every run, including pull requests.
- A rerun of only `publish` after a partial push skips existing `sha-` tags and re-pushes the others from the same artifact (artifacts expire after one day).
- The `workflow_dispatch` `affected` scope compares with `origin/main`; on `main` itself the diff is empty and the selector runs the full suite.

## Orchestrator review

Reviewed `.github/workflows/ci.yml`: workflow-level `permissions: contents: read`; `publish` is the only job with `packages: write`, runs only on `push` to `main`/`v*` tags after `quality`, `unit`, `integration`, `assets`, `build` and `staging-e2e`, so pull requests (including forks) never reach a write token; per-job cancellation for superseded push/PR runs, never for `publish` (own per-ref group, `cancel-in-progress: false`); the app image is built once, saved as a tarball, loaded by `staging-e2e` (`make staging-verify` checks the running image id) and pushed unchanged by `publish`; the second build in `staging-e2e` is only the Playwright runner image (scope `e2e`). Actions are pinned by commit SHA.

Re-executed by the orchestrator on `main`: `rhysd/actionlint:1.7.12` → exit 0; `node --test scripts/tests/` (with `TRACKED_FILES`) → 83/83; `make ci` → exit 0 in 192 s (Pint 109 files, PHPStan no errors, Unit 88 passed, Feature+Integration OK 130 tests / 719 assertions, E2E affected step with 0 specs).

Process note: a push to `origin/main` at 18:55:05 (commit `be7d02a`) was not made by the orchestrator; the Stage 08 agent states it ran no remote-writing command. The source remains unidentified; no harm (the pushed commit was the orchestrator's own docs commit).
