#!/usr/bin/env bash
# Runs the Playwright suite in the e2e container (tests/e2e/Dockerfile) on the
# network of the staging stack. Nothing is bind-mounted: the image holds the
# specs and the fixtures, and the reports are copied out with `docker cp`.
#
#   scripts/run-e2e.sh full       the whole suite
#   scripts/run-e2e.sh affected   only the specs the Git changes can affect
#
# The staging stack has to be up (`make staging`; the Makefile targets do it).
#
# Environment (all optional):
#   E2E_PROJECTS=chromium         comma list of chromium, firefox, webkit, mobile-chromium
#   E2E_WORKERS=<n or 50%>        Playwright workers (default: 50% of the CPUs)
#   E2E_SKIP_BUILD=1              the e2e image already exists (CI builds it with a layer cache)
#   E2E_IMAGE=<name:tag>          image name of the e2e service (docker-compose.test.yml)
#   E2E_REPORT_DIR=.              where playwright-report/ and test-results/ are copied to
#   affected only:
#     E2E_BASE_REF                Git base (default: origin/main, else main)
#     E2E_HEAD_REF                Git head. Unset: HEAD plus uncommitted and untracked files
#     E2E_EVENT / GITHUB_EVENT_NAME   `schedule` and `workflow_dispatch` select the full suite
#                                 (E2E_EVENT=push overrides, e.g. a manual "affected" run)
#   STAGING_ENV_FILE, STAGING_PROJECT and the host port variables as for scripts/compose.sh.
#
# The selection runs inside the e2e image, which has Node and the selector but no
# .git. Git itself runs here, on the host (or the CI runner), and its change list is
# piped in. Without a git history the image cannot answer `--only-changed`, so the
# selector turns such a request into the full suite.
#
# Exit codes: Playwright's own (0 passed, 1 failed), 2 bad usage, 3 stack not up,
# 4 typecheck failed, 1 otherwise.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

log() { echo "run-e2e: $*" >&2; }
die() {
    local code="$1"
    shift
    log "$*"
    exit "$code"
}

mode="${1:-}"
[[ "$mode" == "full" || "$mode" == "affected" ]] || die 2 "usage: run-e2e.sh full|affected"

projects=()
IFS=',' read -r -a requested <<<"${E2E_PROJECTS:-chromium}"
for p in "${requested[@]}"; do
    p="${p// /}"
    case "$p" in
        chromium | firefox | webkit | mobile-chromium) projects+=("--project=$p") ;;
        "") ;;
        *) die 2 "unknown project '$p' in E2E_PROJECTS (chromium, firefox, webkit, mobile-chromium)" ;;
    esac
done
[[ "${#projects[@]}" -gt 0 ]] || die 2 "E2E_PROJECTS is empty"

report_dir="${E2E_REPORT_DIR:-.}"
env_file="${STAGING_ENV_FILE:-.env.staging}"
compose=(bash scripts/compose.sh staging --test)

bash scripts/ensure-app-key.sh "$env_file" >/dev/null

if [[ -z "$("${compose[@]}" ps --status running --services 2>/dev/null | grep -x app || true)" ]]; then
    die 3 "the staging stack is not running (make staging)"
fi

# `schedule:work` starts ticking at the next minute boundary of a fresh scheduler container, and
# the outbox relay (every 10 s) is part of that. Right after a (re)start the first notification
# could wait up to a minute; the first scheduled run (documents:cleanup, every minute) in the
# log proves the ticking has begun. Polled with a deadline, not a fixed sleep.
log "waiting for the scheduler to tick"
deadline=$((SECONDS + 120))
until scheduler_log="$("${compose[@]}" logs --no-color scheduler 2>/dev/null)" && grep -q "documents:cleanup" <<<"$scheduler_log"; do
    [[ "$SECONDS" -lt "$deadline" ]] || die 3 "the scheduler did not run a task within 120 s"
    sleep 2
done

if [[ "${E2E_SKIP_BUILD:-0}" != "1" ]]; then
    log "building the e2e image"
    "${compose[@]}" build e2e
fi

# --- selection ---------------------------------------------------------------------------------

# Prints the changed files as `git diff --name-status` lines, or nothing and a
# non-zero status when no usable Git comparison exists.
changed_files() {
    local head_ref="${E2E_HEAD_REF:-}" base="${E2E_BASE_REF:-}" candidate mb
    if [[ -z "$base" ]]; then
        for candidate in origin/main main; do
            if git rev-parse --verify --quiet "$candidate^{commit}" >/dev/null 2>&1; then
                base="$candidate"
                break
            fi
        done
    fi
    [[ -n "$base" ]] || { log "no base ref: neither E2E_BASE_REF nor origin/main nor main resolves"; return 1; }
    git rev-parse --verify --quiet "$base^{commit}" >/dev/null 2>&1 || { log "base ref '$base' does not resolve to a commit"; return 1; }
    mb="$(git merge-base "$base" "${head_ref:-HEAD}" 2>/dev/null)" || { log "no merge base between '$base' and '${head_ref:-HEAD}' (shallow clone?)"; return 1; }
    log "base $base, merge base $mb, head ${head_ref:-HEAD (and the working tree)}"
    if [[ -n "$head_ref" ]]; then
        git -c core.quotepath=false diff --name-status --no-renames "$mb" "$head_ref" || return 1
    else
        git -c core.quotepath=false diff --name-status --no-renames "$mb" || return 1
        git ls-files --others --exclude-standard | sed 's/^/A\t/'
    fi
}

run_args=()
if [[ "$mode" == "affected" ]]; then
    event="${E2E_EVENT:-${GITHUB_EVENT_NAME:-}}"
    selection=""
    if changes="$(changed_files)"; then
        selection="$(printf '%s\n' "$changes" | "${compose[@]}" run --rm -T --no-deps e2e \
            node scripts/e2e-affected.mjs --files - --format github --event "$event")" \
            || die 1 "the selector failed"
        sel_mode="$(sed -n 's/^mode=//p' <<<"$selection")"
        sel_specs="$(sed -n 's/^specs=//p' <<<"$selection")"
    else
        log "full suite: the changes cannot be determined from Git"
        sel_mode=full
        sel_specs=""
    fi
    shown="${sel_specs:-(none)}"
    [[ "$sel_mode" != "full" ]] || shown="(all)"
    log "selection: mode=$sel_mode specs=$shown"
    case "$sel_mode" in
        none)
            log "no E2E run needed: every changed file is on the ignore list (reasons above)"
            exit 0
            ;;
        subset)
            # shellcheck disable=SC2206 # spec paths contain no spaces
            run_args=($sel_specs)
            ;;
        full) ;;
        *) die 1 "unexpected selector output: '$sel_mode'" ;;
    esac
fi

# --- run ---------------------------------------------------------------------------------------

log "typecheck of the E2E sources"
"${compose[@]}" run --rm -T --no-deps e2e npm run --silent typecheck || die 4 "typecheck failed"

name="${STAGING_PROJECT:-documents-safe-staging}-e2e-run-$$"
cleanup() { docker rm -f "$name" >/dev/null 2>&1 || true; }
trap cleanup EXIT

log "playwright test ${projects[*]} ${run_args[*]}"
set +e
# A named container without --rm survives the run, so the reports can be copied out.
"${compose[@]}" run -T --no-deps --name "$name" e2e \
    npx playwright test "${projects[@]}" --pass-with-no-tests "${run_args[@]}"
status=$?
set -e

# Copy the reports whatever the outcome; a run without specs may produce none.
mkdir -p "$report_dir"
for artifact in playwright-report test-results; do
    rm -rf "${report_dir:?}/$artifact"
    if docker cp "$name:/e2e/$artifact" "$report_dir/$artifact" >/dev/null 2>&1; then
        log "copied $artifact to $report_dir/$artifact"
    else
        log "no $artifact produced"
    fi
done

exit "$status"
