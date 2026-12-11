#!/usr/bin/env bash
# Zero-downtime production deployment of one release.
#
#   scripts/deploy.sh [TAG]              deploy TAG (default: IMAGE_TAG, the
#                                        release recorded last, then the env file)
#   scripts/deploy.sh --rollback TAG     the same procedure for an older tag
#
# Run it through `make production-deploy TAG=...`. Never prompts.
#
# Steps (MAIN_PROMPT 9.3):
#   1  validate the env file, Traefik selection and `compose config`
#   2  take the deployment lock (flock on <state>/deploy.lock)
#   3  check the docker-rollout plugin and its version
#   4  pull ${APP_IMAGE}:${TAG}                      (SKIP_PULL=1: image is local)
#   5  check the OCI labels of the image against TAG
#   6  start missing infrastructure with --no-recreate (rabbitmq, mysql, redis)
#   7  run migrations once, from a one-off container of the new image
#   8  roll out `app` (new containers first, old ones drained, then stopped)
#   9  recreate scheduler and queue-worker
#  10  verify readiness, then record the release in <state>/
#
# The database is never rolled back and no seeder runs. Migrations must be
# backward compatible with the release that is still running (expand and
# contract); see README, section "Rollback".
#
# Environment (all optional):
#   PROD_ENV_FILE=.env        PROD_PROJECT=documents-safe
#   DEPLOY_STATE_DIR=.deploy  lock, `current` and `releases.log`
#   SKIP_PULL=1               do not pull (image already present, e.g. smoke test)
#   EXPECT_REVISION=<sha>     also require this revision label (prefix allowed)
#   ROLLOUT_VERSION=v0.14     plugin version that has to be installed
#   ROLLOUT_TIMEOUT=120       seconds the new containers get to become healthy
#   ROLLOUT_SETTLE=5          seconds between "new is healthy" and draining the
#                             old one, so Traefik has learned about the new one
#   DRAIN_SECONDS=<n>         pause after the drain flag; default is derived from
#                             the old container's health check (interval x
#                             retries + timeout) plus DRAIN_MARGIN (10)
#   READY_TIMEOUT=120         seconds for the final readiness verification
#
# Exit codes:
#   0   deployed and verified          2   bad usage, env file or configuration
#   3   another deployment is running  4   docker-rollout plugin missing or wrong version
#   5   image pull failed              6   image labels do not match the release
#   7   infrastructure did not start   8   migrations failed (nothing was rolled out)
#   9   rollout failed: the old containers keep serving, new ones were removed
#   10  scheduler / queue-worker could not be recreated
#   11  readiness verification failed after the rollout
#   12  release could not be recorded
#   1   unexpected failure (the line is printed)
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

trap 'echo "deploy.sh: unexpected failure at line $LINENO" >&2' ERR

log() { printf '%s deploy: %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*"; }
fail() {
    local code="$1"
    shift
    printf '%s deploy: ERROR (exit %s): %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$code" "$*" >&2
    exit "$code"
}

usage() {
    sed -n '2,/^set -Eeuo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
}

# --- arguments -----------------------------------------------------------------

action=deploy
tag=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        --rollback) action=rollback ;;
        -h | --help) usage; exit 0 ;;
        TAG=*) tag="${1#TAG=}" ;;
        -*) usage; fail 2 "unknown option '$1'" ;;
        *) tag="$1" ;;
    esac
    shift
done

env_file="${PROD_ENV_FILE:-.env}"
project="${PROD_PROJECT:-documents-safe}"
state_dir="${DEPLOY_STATE_DIR:-.deploy}"
rollout_version="${ROLLOUT_VERSION:-v0.14}"
rollout_timeout="${ROLLOUT_TIMEOUT:-120}"
rollout_settle="${ROLLOUT_SETTLE:-5}"
drain_margin="${DRAIN_MARGIN:-10}"
ready_timeout="${READY_TIMEOUT:-120}"

for pair in "ROLLOUT_TIMEOUT:$rollout_timeout" "ROLLOUT_SETTLE:$rollout_settle" "DRAIN_MARGIN:$drain_margin" \
    "READY_TIMEOUT:$ready_timeout" "DRAIN_SECONDS:${DRAIN_SECONDS:-0}"; do
    [[ "${pair#*:}" =~ ^[0-9]+$ ]] || fail 2 "${pair%%:*} must be a whole number of seconds"
done

compose() { bash scripts/compose.sh production "$@"; }
rollout() { bash scripts/compose.sh production --rollout "$@"; }

# in_list <needle> <newline separated list>
in_list() { [[ $'\n'"$2"$'\n' == *$'\n'"$1"$'\n'* ]]; }

[[ -f "$env_file" ]] || fail 2 "env file '$env_file' not found (create it from .env.example)"

# --- 1. release tag and validation -------------------------------------------------

current_file="$state_dir/current"
previous="none"
[[ -s "$current_file" ]] && previous="$(head -n 1 "$current_file" | tr -d '\r')"

if [[ -z "$tag" ]]; then
    [[ "$action" == "deploy" ]] || fail 2 "rollback needs an explicit release tag or commit SHA"
    tag="${TAG:-${IMAGE_TAG:-}}"
    [[ -z "$tag" && "$previous" != "none" ]] && tag="$previous"
    [[ -z "$tag" ]] && tag="$(read_var "$env_file" IMAGE_TAG)"
fi
[[ -n "$tag" && "$tag" != *CHANGE_ME* ]] || fail 2 "no release tag: pass TAG=<tag> (or set IMAGE_TAG)"
[[ "$tag" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$ ]] || fail 2 "'$tag' is not a valid image tag"
[[ "$tag" != "latest" ]] || fail 2 "'latest' is not a release: use an immutable tag or commit SHA"

app_image="$(env_value "$env_file" APP_IMAGE)"
[[ -n "$app_image" ]] || fail 2 "APP_IMAGE is empty in $env_file"
image="$app_image:$tag"

# The shell wins over the env file in Compose, so this selects the release for
# every compose and rollout call below.
export IMAGE_TAG="$tag"

log "$action of $image (project $project, env file $env_file)"
command -v docker >/dev/null 2>&1 || fail 2 "docker is not installed"
command -v flock >/dev/null 2>&1 || fail 2 "flock is not installed"
compose --preflight >/dev/null || fail 2 "environment or Compose configuration is invalid (run: bash scripts/compose.sh production --preflight)"

# --- 2. lock --------------------------------------------------------------------------

mkdir -p "$state_dir"
exec 9>"$state_dir/deploy.lock"
flock -n 9 || fail 3 "another deployment is running (lock: $state_dir/deploy.lock)"

# --- 3. docker-rollout ---------------------------------------------------------------

rollout_out="$(docker rollout --version 2>/dev/null)" \
    || fail 4 "the docker-rollout plugin is not installed (run: make install-rollout)"
[[ "${rollout_out##* }" == "$rollout_version" ]] \
    || fail 4 "docker-rollout is '$rollout_out', this repository pins $rollout_version (run: make install-rollout)"

# --- 4. pull -----------------------------------------------------------------------------

if [[ "${SKIP_PULL:-0}" == "1" ]]; then
    log "SKIP_PULL=1: using the local image"
    docker image inspect "$image" >/dev/null 2>&1 || fail 5 "image $image is not present locally"
else
    log "pulling $image"
    docker pull --quiet "$image" >/dev/null || fail 5 "cannot pull $image (registry login, tag name?)"
fi

# --- 5. image belongs to the requested release ---------------------------------------

label() { docker image inspect --format "{{ index .Config.Labels \"$1\" }}" "$image"; }
img_version="$(label org.opencontainers.image.version)"
img_revision="$(label org.opencontainers.image.revision)"

# True when the labels name the release `tag` stands for: the version label
# equals the tag (a leading v is ignored), or the tag is a commit SHA (full,
# abbreviated, or sha-<abbreviated>) that starts the revision label.
release_matches() {
    local want="${1#v}" version="${2#v}" revision="${3,,}" sha="${1,,}"
    [[ -n "$version" && "$version" != "dev" && "$want" == "$version" ]] && return 0
    sha="${sha#sha-}"
    [[ "$revision" =~ ^[0-9a-f]{7,64}$ && "$sha" =~ ^[0-9a-f]{7,64}$ && "$revision" == "$sha"* ]] && return 0
    return 1
}

release_matches "$tag" "$img_version" "$img_revision" \
    || fail 6 "image $image does not belong to release '$tag' (labels: version='$img_version' revision='$img_revision')"
if [[ -n "${EXPECT_REVISION:-}" && "${img_revision,,}" != "${EXPECT_REVISION,,}"* ]]; then
    fail 6 "image revision '$img_revision' does not match EXPECT_REVISION"
fi
log "image labels match: version=$img_version revision=$img_revision"

# --- 6. infrastructure (never recreated by a release) ---------------------------------

mapfile -t configured < <(compose config --services)
has_service() { in_list "$1" "$(printf '%s\n' "${configured[@]}")"; }

infra=(rabbitmq)
for svc in mysql redis; do
    has_service "$svc" && infra+=("$svc")
done
log "starting missing infrastructure without recreating it: ${infra[*]}"
compose up -d --no-recreate --wait "${infra[@]}" || fail 7 "infrastructure did not become healthy (${infra[*]})"

# --- 7. migrations, once, from the new image -------------------------------------------

# ASSET_SYNC=false: the one-off container must not publish assets or prune.
log "running migrations with $image"
compose run --rm --no-deps -T -e ASSET_SYNC=false app php artisan migrate --force \
    || fail 8 "migrations failed; nothing was rolled out, the running release is untouched"

# --- 8. rolling update of app -------------------------------------------------------------

old_ids="$(compose ps --quiet app || true)"
first_old="$(printf '%s\n' "$old_ids" | head -n 1)"

# Seconds the old container needs to turn unhealthy after /tmp/drain exists:
# interval x retries + timeout of its own health check, plus a margin. Requests
# already running finish during this pause and during stop_grace_period.
drain="${DRAIN_SECONDS:-0}"
if [[ "$drain" -eq 0 ]]; then
    interval=5 retries=3 hc_timeout=3
    if [[ -n "$first_old" ]]; then
        hc="$(docker inspect --format '{{.Config.Healthcheck.Interval.Seconds}} {{.Config.Healthcheck.Retries}} {{.Config.Healthcheck.Timeout.Seconds}}' "$first_old" 2>/dev/null || true)"
        if [[ "$hc" =~ ^([0-9]+)(\.[0-9]+)?\ ([0-9]+)\ ([0-9]+)(\.[0-9]+)?$ ]]; then
            interval="${BASH_REMATCH[1]}" retries="${BASH_REMATCH[3]}" hc_timeout="${BASH_REMATCH[4]}"
        fi
    fi
    drain=$((interval * retries + hc_timeout + drain_margin))
fi

# Removes the app containers this rollout created, but only while at least one
# old container is still healthy, i.e. still in Traefik's rotation. If the old
# ones are gone or already drained (unhealthy), the new ones are all that is
# left to serve.
remove_new_app_containers() {
    local id old_healthy=0
    for id in $old_ids; do
        [[ "$(docker inspect --format '{{.State.Running}} {{if .State.Health}}{{.State.Health.Status}}{{end}}' "$id" 2>/dev/null || true)" == "true healthy" ]] \
            && old_healthy=$((old_healthy + 1))
    done
    if [[ -n "$old_ids" && "$old_healthy" -eq 0 ]]; then
        log "no previous app container is healthy any more: keeping the new ones"
        return 0
    fi
    for id in $(compose ps -a --quiet app || true); do
        in_list "$id" "$old_ids" || docker rm -f "$id" >/dev/null 2>&1 || true
    done
}

log "rolling out app (drain pause ${drain}s, health timeout ${rollout_timeout}s)"
if ! rollout app --timeout "$rollout_timeout" --wait-after-healthy "$rollout_settle" \
    --pre-stop-hook "touch /tmp/drain && sleep $drain"; then
    remove_new_app_containers
    log "app containers now: $(compose ps --quiet app | wc -l | tr -d ' ') (the previous ones keep serving)"
    fail 9 "rollout of app failed; the previous release is still serving, new containers were removed"
fi

# --- 9. background services ----------------------------------------------------------------

# Compose stops the old container (SIGTERM, then stop_grace_period) before it
# creates the new one, so two schedulers never run side by side; Redis locks
# (withoutOverlapping / onOneServer) cover a task that is still running.
log "recreating scheduler and queue-worker"
compose up -d --no-deps --force-recreate scheduler queue-worker \
    || fail 10 "scheduler / queue-worker could not be recreated (the new app is serving; fix and run the deploy again)"

# --- 10. readiness and record -----------------------------------------------------------------

verify_problems=""

# Sets verify_problems and returns 1 when something is not ready.
verify_once() {
    local svc id out state health img apps=0
    verify_problems=""
    for svc in app scheduler queue-worker "${infra[@]}"; do
        local ids
        ids="$(compose ps -a --quiet "$svc" || true)"
        if [[ -z "$ids" ]]; then
            verify_problems+="$svc: no container; "
            continue
        fi
        for id in $ids; do
            out="$(docker inspect --format '{{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{else}}-{{end}} {{.Config.Image}}' "$id")"
            read -r state health img <<<"$out"
            [[ "$state" == "running" ]] || verify_problems+="$svc: $state; "
            [[ "$health" == "-" || "$health" == "healthy" ]] || verify_problems+="$svc: health $health; "
            case "$svc" in
                app | scheduler | queue-worker)
                    [[ "$img" == "$image" ]] || verify_problems+="$svc: runs another image; "
                    ;;
            esac
            if [[ "$svc" == "app" ]]; then
                apps=$((apps + 1))
                docker exec "$id" curl -fsS -o /dev/null --max-time 5 http://127.0.0.1:8000/health 2>/dev/null \
                    || verify_problems+="app: /health fails; "
            fi
        done
    done
    [[ "$apps" -ge 1 ]] || verify_problems+="app: not running; "
    [[ -z "$verify_problems" ]]
}

log "verifying readiness (up to ${ready_timeout}s)"
deadline=$((SECONDS + ready_timeout))
stable=0
until [[ "$stable" -ge 2 ]]; do
    if verify_once; then
        stable=$((stable + 1))
    else
        stable=0
    fi
    [[ "$stable" -ge 2 ]] && break
    if [[ "$SECONDS" -ge "$deadline" ]]; then
        fail 11 "not ready after ${ready_timeout}s: ${verify_problems:-unstable}. The release is deployed but unhealthy; fix it or roll back (make production-rollback TAG=<tag>)"
    fi
    sleep 3
done

record() {
    local tmp
    tmp="$(mktemp "$state_dir/.current.XXXXXX")"
    printf '%s\n' "$tag" >"$tmp"
    mv "$tmp" "$current_file"
    printf '%s action=%s tag=%s revision=%s version=%s previous=%s\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$action" "$tag" "$img_revision" "$img_version" "$previous" \
        >>"$state_dir/releases.log"
}
record || fail 12 "release deployed and healthy, but $state_dir could not be updated"

log "done: $tag is live (previous: $previous)"
