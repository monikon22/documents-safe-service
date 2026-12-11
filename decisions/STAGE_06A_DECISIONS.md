# Stage 06a: Affected E2E spec selection (draft)

## Implemented functionality

- `tests/e2e/affected-map.json`: the catalog of the eight spec files from contract 3.11, an `ignore` list and ordered `rules` (glob, specs, reason). It covers routes, controllers, services, models, migrations, Blade, frontend JS/CSS, config, fixtures, Docker and infrastructure, lockfiles and the messaging code (`Jobs`, `Mail`, `Queue`, `Services/Outbox`, mail views).
- `scripts/e2e-affected.mjs` (Node 24+, ESM, no npm packages). It reads the change set from Git (or from `--files`), classifies each file and prints one of three modes:
  - `full`: run everything,
  - `subset`: run the listed specs and, if `only_changed` is set, also the `--only-changed` run,
  - `none`: skip E2E, only when every changed file is on the ignore list.
- Options: `--base`, `--head`, `--event`, `--files <path|->`, `--format text|json|github`, `--specs-dir`, `--map`. Defaults come from `E2E_BASE_REF` (else `origin/main`) and `GITHUB_EVENT_NAME`.
- Everything the script decides is logged to stderr: base, head, merge base, each changed file with its rule and reason, final mode and spec list.
- `scripts/tests/e2e-affected.test.mjs`: 62 `node:test` cases, including temporary Git repositories for the diff, rename, shallow clone and merge-base cases.

### Output contract for the Stage 06 / 08 wiring

| Key | Meaning |
|---|---|
| `mode` | `full`, `subset` or `none` |
| `specs` | space-separated repo-relative spec paths; empty for `full` and `none` |
| `only_changed` | `--only-changed=<merge-base sha>` or empty |
| `reasons` | multi-line block, one line per decision |

`full` means run the whole suite (empty `specs` is not a skip). `none` means skip. In `subset`, `specs` may be empty when only E2E helper files changed; then `only_changed` is set.

Playwright treats positional file filters and `--only-changed` as an intersection, so they cannot be combined in one command. When both are present the caller runs two invocations: `playwright test <specs>` and `playwright test --only-changed=<sha> --pass-with-no-tests`. Specs selected twice just run twice, which is harmless. The positional arguments are regular expressions matched against the file path, so the dots in `.spec.ts` are not escaped; this is fine for these names.

## Decisions & rationale

- **Map plus `--only-changed`.** Playwright's import graph only sees TypeScript. A change in a controller, a migration or a Blade file is invisible to it, so the map carries the PHP and frontend knowledge. `--only-changed` is used only for E2E TypeScript outside `support/` and `specs/` (page objects, for example), where it is exact. Everything under `tests/e2e/support/**` selects the full suite because every spec imports it.
- **Rules: first match wins.** Specific rules come before general ones (`DocumentController.php` before `app/Http/**`). Catch-alls such as `app/**`, `config/**`, `resources/**` map to `ALL`, so a new unlisted file in a known directory is safe by default.
- **Ignore list is checked first** and kept narrow: docs, PHPUnit tests and config, code style config, the selector and its tests, and `ghcr-retention.yml`. Other workflow files and `.gitattributes` still select the full suite. Changes to the map itself also select the full suite.
- **Special `specs` values in the map**: `ALL`, `SELF` (the changed spec runs itself) and `ONLY_CHANGED`.
- **Fallback to the full suite** when:
  - the event is `schedule` or `workflow_dispatch` (pass `--event push` to override; the nightly workflow never should),
  - the base ref is missing or does not resolve (including the all-zero SHA of a new branch), there is no merge base (shallow clone), or `git diff` fails,
  - any file matches an `ALL` rule or no rule at all,
  - the change set is empty (a push to `main` with the default base yields an empty diff, and skipping E2E there would be wrong),
  - only specs were deleted, so the selection would be empty,
  - a helper was deleted (importers that did not change may break),
  - the map selects a spec that is missing on disk (map drift),
  - `--only-changed` is needed but no base is known (`--files` without `--base`).
- **Two kinds of "unknown spec".** A name in a rule that is not in the map's own catalog makes the map invalid (exit 2). A cataloged name that is not on disk is drift and gives the full suite with a log line. The specs do not exist until Stage 06, so every real run until then ends in `full`. The tests use a fixture directory.
- **Diff command**: `git diff --name-status -z --no-renames <merge-base> <head>`. A rename shows up as the old path (deleted) plus the new one, and unusual file names are not quoted. The merge base, not the base branch tip, is passed to `--only-changed`.
- **Own glob matcher** (about 30 lines) instead of `path.matchesGlob`: dotfiles (`.env.staging`, `.github/**`) and `**` matching zero directories behave the same on every Node version, and the matcher is unit tested. Supports `**`, `*`, `?` and `{a,b}`.
- Argument and map errors exit 2; any Git problem is a fallback to `full` with exit 0.

## Modified components

New files only: `tests/e2e/affected-map.json`, `scripts/e2e-affected.mjs`, `scripts/tests/e2e-affected.test.mjs`, this file. The Makefile and the workflows are untouched; Stage 06 adds `test-e2e-affected`, Stage 08 consumes the `github` format.

## Validation

```
docker run --rm -v "<worktree>:/app" -v "<scratch>:/scratch" -e TRACKED_FILES=/scratch/tracked.txt -w /app node:26.15.0-alpine \
  sh -c 'apk add --no-cache git >/dev/null; git config --global --add safe.directory "*"; node --test scripts/tests/'
```

Result: 62 tests, 62 passed, 0 failed (Node 26.15.0). `TRACKED_FILES` holds `git ls-files` from the host, because a worktree's `.git` file is not usable inside the container; without it the test falls back to `git ls-files` itself. One test asserts that every tracked path and every path from the target layout (3.1) hits a rule or the ignore list.

Examples with a fixture specs directory (`--base abc123`):

| Changed files | Result |
|---|---|
| `resources/views/documents/index.blade.php` | `subset`: documents-delete, documents-list, expiration, navigation, responsive |
| `app/Jobs/SendDocumentDeletedNotification.php`, `README.md` | `subset`: documents-delete, expiration, notifications |
| `README.md`, `decisions/x.md` | `none` |
| `composer.lock` | `full` |

## Commits

- `395dd8f` feat(e2e): add affected spec map
- `9fb46d1` feat(e2e): select affected playwright specs from git changes
- `45e2ba6` test(e2e): cover affected spec selection
- docs(stage-06a): add decisions draft (this file)

## Known limitations

- The map is hand-maintained. New files under a known directory are safe (catch-alls give `full`), but a new spec has to be added to the catalog and to the relevant rules, or it only runs when it is edited.
- Narrow rules assume the Stage 03-05 file names from contract 3.1. If a service or view is named differently it falls into a catch-all, which is safe but less precise.
- The `ONLY_CHANGED` mode needs a second Playwright invocation and `--pass-with-no-tests`; the wiring is Stage 06/08 work.
- Selection looks at paths only. A change in a shared base class under a narrowly mapped directory is not detected by the narrow rule; keep shared code in paths that fall under `ALL` rules.
- Until Stage 06 creates the specs, drift detection sends every real selection to `full`.

## Orchestrator review

Reviewed `395dd8f..8952a8d`; map rules checked (ignore list first, first-match rules, `ALL` for infrastructure, lockfiles, migrations, models, config, shared fixtures). Re-executed: `node --test scripts/tests/` in `node:26.15.0-alpine` with `TRACKED_FILES=<path to git ls-files output>` → 62/62 pass. Finding (carried to Stage 06): `scripts/ghcr-retention.mjs` (from Stage 08a) is unmapped and would trigger the full suite — add it to the ignore list. Merged in `ad78ae1`.
