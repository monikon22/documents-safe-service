# Stage 08a — GHCR retention workflow (draft)

## Implemented functionality

- `.github/workflows/ghcr-retention.yml`: weekly schedule (Sundays 03:17 UTC) plus `workflow_dispatch`. Inputs: `dry_run` (default `true`), `keep_recent`, `untagged_max_age_days`, `protected_tags_regex`.
- `scripts/ghcr-retention.mjs` (Node 24+, ESM, no npm dependencies): lists the versions of `ghcr.io/<owner>/<repository>-app` through the GitHub Packages REST API, fetches the manifests of kept images from `https://ghcr.io/v2/`, builds a plan and deletes (or only logs in dry-run mode).
- `scripts/tests/ghcr-retention.test.mjs`: 19 `node:test` cases (policy, child/attestation protection, dry-run, owner type, pagination, abort on unreadable manifest).

### Policy

| Version kind | Rule |
|---|---|
| tag `latest` or stable semver (`vX.Y.Z`, `X.Y.Z`) | always kept |
| tag matching `protected_tags_regex` (default `^(prod\|production\|release\|rollback\|deploy)([-_.].+)?$`) | always kept |
| untagged | deleted when older than `untagged_max_age_days` (30), else kept |
| temporary: every tag matches `^(pr\|tmp\|temp\|cache\|buildcache)[-_.].+$` | deleted when older than 30 days, else kept; does not use the "recent" budget |
| regular tagged (commit SHA, branch, pre-release semver) | newest `keep_recent` (10) by `created_at` kept; the rest deleted only if also older than 30 days |
| any version referenced by a kept version | kept (see below) |

"Successful" versions: the publish job (Stage 08) pushes only after tests pass, so every tagged version in the package is a successful one by construction. The script does not query CI status.

Child protection: for every kept tagged version the script fetches the manifest by digest. Image indexes list per-platform manifests and buildx attestation (provenance/SBOM) manifests as `manifests[]` entries, so these are collected as referenced digests (nested indexes are followed). Referenced versions are never deleted, even when untagged and old. If any kept manifest cannot be fetched, the run aborts before any DELETE call.

### Scheduled vs manual dry-run

- Manual: `dry_run` input, default `true`.
- Scheduled: dry-run unless the repository variable `GHCR_RETENTION_DRY_RUN` is exactly `false`. A fresh repository therefore only logs until the owner enables deletion.
- Other repository variables (used when the dispatch input is empty and on schedule): `GHCR_RETENTION_KEEP_RECENT`, `GHCR_RETENTION_UNTAGGED_MAX_AGE_DAYS`, `GHCR_RETENTION_PROTECTED_TAGS_REGEX`, `GHCR_RETENTION_TEMPORARY_TAGS_REGEX`.
- The script itself also defaults to dry-run unless `DRY_RUN=false`.

## Decisions & rationale

- **Action vs script.** Checked on 2026-12-11:
  - `snok/container-retention-policy` v3.1.0: protects multi-arch children, has `cut-off`, `keep-n-most-recent`, `dry-run`. Gaps: no "always keep semver/latest, count only the rest" rule (only the `skip-shas`/tag filters), `keep-n-most-recent` never touches untagged versions, attestation handling is not documented, and with `GITHUB_TOKEN` the `*`/`!` wildcards are unavailable.
  - `actions/delete-package-versions@v5`: only `min-versions-to-keep`, `ignore-versions` (regex on version name), `delete-only-untagged-versions`; no manifest/attestation awareness.
  - Neither satisfies all rules together, so a small dependency-free script with a pure, unit-tested planner is used.
- **Regular versions beyond N need to be old as well.** MAIN_PROMPT says "at least 10 most recent"; adding the 30-day condition keeps a rollback window for busy branches.  The same knob also governs untagged and temporary versions, so do not set it to 0: that would delete unreferenced untagged versions immediately, including children of an index being pushed at that moment.
- **Referrer-style tags** (`sha256-<digest>.sig`, cosign) are not special-cased: the project only produces buildx attestations, which live inside the index.
- **Owner type.** `GET /users/{owner}` returns `User` or `Organization`; the script picks `/users/...` or `/orgs/...` package endpoints. `OWNER_TYPE` can override it.
- **Registry auth.** Token endpoint `https://ghcr.io/token` with basic auth (`GITHUB_ACTOR:GITHUB_TOKEN`); falls back to a bearer of the base64-encoded token.
- **Concurrency.** Group `ghcr-retention`, `cancel-in-progress: false`: a running deletion is never interrupted.
- **Permissions.** Workflow level `contents: read`, `packages: write`; checkout uses `persist-credentials: false` and a sparse checkout of `scripts/`.
- **Pinned actions (SHAs verified through the GitHub API on 2026-12-11).** `actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1` (v7.0.1), `actions/setup-node@8fccf151e3ba8038c300f83b40c8fd1e94f9c5ce` (v7.2.0).
- **Package name.** The script derives `<repository>-app` from `GITHUB_REPOSITORY` (lower-cased) instead of `github.event.repository.name`, which is not guaranteed to be populated on `schedule` events. The result is identical to the publish job's image name.
- `DELETE` returning 404 counts as success (already gone); other errors are collected, remaining deletions continue, the job fails at the end.

## Modified components

New files only: `.github/workflows/ghcr-retention.yml`, `scripts/ghcr-retention.mjs`, `scripts/tests/ghcr-retention.test.mjs`, this file. Nothing existing was changed. Stage 08 (`ci.yml` nightly) can call this workflow (`workflow_call` is not enabled; nightly can trigger it via `gh workflow run` or the schedule here already covers it).

## Validation

Run from Git Bash in the worktree (`W="$(pwd -W)"`):

```
MSYS_NO_PATHCONV=1 docker run --rm -v "$W:/app" -w /app node:26.15.0-alpine node --test scripts/tests/
# tests 19, pass 19, fail 0

MSYS_NO_PATHCONV=1 docker run --rm -v "$W:/repo" -w /repo rhysd/actionlint:1.7.12 -color
# no findings, exit 0 (shellcheck included)
```

`rhysd/actionlint:1.7.12` was the newest numbered tag on Docker Hub on 2026-12-11. `actionlint -verbose` confirmed that `.github/workflows/ghcr-retention.yml` was linted. `setup-node` has `package-manager-cache: false` (the sparse checkout still brings the root `package.json`). The CLI entry point was also smoke-tested without a token (`::error::GITHUB_TOKEN is required`, exit 1).

## Commits

- `d283b86` ci(retention): add ghcr retention planner
- `40ab2a2` test(ci): cover ghcr retention policy
- `600aa90` ci(retention): add scheduled ghcr retention workflow
- `d662da8` docs(stage-08a): add decisions draft
- `docs(stage-08a): record the commit hashes` (setup-node cache opt-out, doc fixes)

## Known limitations

- There is no remote, so the workflow and the real GHCR/GitHub API calls were never executed. The mocked fetch reflects the documented API shapes (`Link: rel="next"` pagination, `metadata.container.tags`, `manifests[]`), not captured responses.
- The GHCR token handshake (basic auth vs base64 bearer) is the least certain part; if it fails the run aborts before deleting anything.
- Deleting with `GITHUB_TOKEN` requires the package to grant the repository the Admin role. Packages published by this repository's workflow get it by default; a package created elsewhere must be linked manually (package settings, "Manage Actions access").
- A package that is private to a user account and not linked to the repository cannot be managed by `GITHUB_TOKEN`; use a PAT with `delete:packages` in that case (not implemented).
- Stage 08 must keep buildx attestations inside the image index; referrer-style tags (`sha256-<digest>`, cosign) would count as regular tagged versions.
- Regular versions older than 30 days and beyond N are deleted without checking CI status.

### First run once a remote exists

```
gh workflow run ghcr-retention.yml -f dry_run=true
gh run watch
gh run view --log   # look for KEEP / REMOVE lines and the summary
# enable real deletion for scheduled runs only after reviewing the dry-run:
gh variable set GHCR_RETENTION_DRY_RUN --body false
gh workflow run ghcr-retention.yml -f dry_run=false   # optional manual real run
```

## Orchestrator review

Reviewed `d283b86..257feb2`: least-privilege permissions, non-cancelling concurrency group, SHA-pinned actions, dry-run default for scheduled runs, reference-graph protection of child/attestation manifests, abort before deleting when a kept manifest cannot be resolved. Re-executed: `node --test scripts/tests/` → 19/19 pass; `rhysd/actionlint:1.7.12` → exit 0. Accepted judgment calls: tagged versions beyond the newest N are removed only when also older than the age cutoff (more conservative than required). Not executable against GHCR without a remote (documented). Merged in the first `chore(merge)` commit after `ea72610`.
