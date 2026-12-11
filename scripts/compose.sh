#!/usr/bin/env bash
# Runs docker compose for one environment with the right env files, project
# name and compose files.
#
#   scripts/compose.sh staging    [--test] <docker compose args...>
#   scripts/compose.sh production          <docker compose args...>
#   scripts/compose.sh production --rollout <docker rollout args...>
#   scripts/compose.sh production --preflight
#
# --rollout runs `docker rollout` with the same project, compose files, env
# files and exported variables (it needs exactly the set Compose gets).
# --preflight validates the selection (env file, Traefik mode, external
# network) and prints it; it starts nothing.
#
# Production adds the Traefik overrides the env file asks for: TRAEFIK_ENABLED
# adds docker-compose.traefik.yml, TRAEFIK_TLS_ENABLED the -tls file and a
# non-empty TRAEFIK_CERT_RESOLVER the -acme file. COMPOSE_PROFILES in the env
# file is read by Compose itself (--env-file), no --profile is needed.
#
# Environment overrides (the Makefile forwards its variables):
#   STAGING_ENV_FILE (.env.staging)  STAGING_PROJECT (documents-safe-staging)
#   PROD_ENV_FILE    (.env)          PROD_PROJECT    (documents-safe)
#   DEPLOY_STATE_DIR (.deploy)       holds `current`, the tag deployed last
#   IMAGE_TAG, APP_REVISION, APP_VERSION   beat the values in the env file
#     (production: IMAGE_TAG falls back to the release in DEPLOY_STATE_DIR/current
#     before the env file's value, so routine commands act on what is deployed)
#   TEST_IMAGE (documents-safe-dev:local)  image name of the `tests` service
#   STAGING_HTTP_PORT, MAILPIT_UI_PORT, RABBITMQ_UI_PORT   host ports; exported
#     shell variables win over the env file during Compose interpolation
#
# The env file is passed to Compose twice: as --env-file for interpolation and,
# through APP_ENV_FILE, as env_file for the containers. The optional companion
# file (key material) is added the same way after it.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

die() {
    echo "compose.sh: $*" >&2
    exit 1
}

target="${1:-}"
[[ -n "$target" ]] || die "usage: compose.sh <staging|production> [--test] <compose args...>"
shift

with_tests=0
if [[ "${1:-}" == "--test" ]]; then
    with_tests=1
    shift
fi

action=compose
if [[ "${1:-}" == "--rollout" || "${1:-}" == "--preflight" ]]; then
    [[ "$target" == "production" ]] || die "${1} is only available for production"
    action="${1#--}"
    shift
fi

compose_files=(-f docker-compose.yml)
profile_args=()
case "$target" in
    staging)
        env_file="${STAGING_ENV_FILE:-.env.staging}"
        project="${STAGING_PROJECT:-documents-safe-staging}"
        compose_files+=(-f docker-compose.staging.yml)
        # Staging always runs its own MySQL and Redis.
        profile_args=(--profile internal-dbs)
        default_local="${env_file}.local"
        ;;
    production)
        [[ "$with_tests" -eq 0 ]] || die "--test is only available for staging"
        env_file="${PROD_ENV_FILE:-.env}"
        project="${PROD_PROJECT:-documents-safe}"
        default_local=""
        ;;
    *) die "unknown target '$target' (staging or production)" ;;
esac
[[ "$with_tests" -eq 0 ]] || compose_files+=(-f docker-compose.test.yml)

if [[ ! -f "$env_file" ]]; then
    hint="create it from .env.example"
    [[ "$target" == "staging" ]] && hint="it ships with the repository (git checkout -- .env.staging)"
    die "env file '$env_file' not found: $hint"
fi

# Production: the release deployed last is the default image tag, so status,
# logs, migrate and stop work without repeating TAG=.
state_dir="${DEPLOY_STATE_DIR:-.deploy}"
if [[ "$target" == "production" && -z "${IMAGE_TAG:-}" && -s "$state_dir/current" ]]; then
    IMAGE_TAG="$(head -n 1 "$state_dir/current" | tr -d '\r')"
    export IMAGE_TAG
fi

# Names only, never values.
for name in APP_IMAGE IMAGE_TAG; do
    if [[ -z "$(read_var "$env_file" "$name")" && -z "${!name:-}" ]]; then
        die "$name is empty in $env_file"
    fi
done
if [[ "$target" == "production" ]]; then
    placeholders="$({ grep -E '^[A-Z0-9_]+=.*CHANGE_ME' "$env_file" || true; } | cut -d= -f1 | tr '\n' ' ')"
    # IMAGE_TAG is a placeholder in the template on purpose; a tag given on the
    # command line or recorded by the last deployment replaces it.
    if [[ -n "${IMAGE_TAG:-}" ]]; then
        placeholders="$(printf '%s' "$placeholders" | tr ' ' '\n' | grep -vx IMAGE_TAG | tr '\n' ' ' || true)"
    fi
    [[ -z "$placeholders" ]] || die "placeholders left in $env_file: $placeholders"
fi

# Traefik overrides (production only; staging publishes a host port instead).
traefik_mode=off
traefik_network=""
if [[ "$target" == "production" ]]; then
    enabled="$(env_value "$env_file" TRAEFIK_ENABLED)"
    tls="$(env_value "$env_file" TRAEFIK_TLS_ENABLED)"
    resolver="$(env_value "$env_file" TRAEFIK_CERT_RESOLVER)"
    for pair in "TRAEFIK_ENABLED:$enabled" "TRAEFIK_TLS_ENABLED:$tls"; do
        case "${pair#*:}" in
            true | false | "") ;;
            *) die "${pair%%:*} must be true or false" ;;
        esac
    done
    if [[ "$enabled" == "true" ]]; then
        traefik_mode=http
        traefik_network="$(env_value "$env_file" TRAEFIK_NETWORK)"
        compose_files+=(-f docker-compose.traefik.yml)
        if [[ "$tls" == "true" ]]; then
            traefik_mode=tls
            compose_files+=(-f docker-compose.traefik-tls.yml)
            if [[ -n "$resolver" ]]; then
                traefik_mode=acme
                compose_files+=(-f docker-compose.traefik-acme.yml)
            fi
        elif [[ -n "$resolver" ]]; then
            die "TRAEFIK_CERT_RESOLVER needs TRAEFIK_TLS_ENABLED=true (or leave it empty)"
        fi
        # TLS, APP_URL and the session cookie must agree: a Secure cookie over
        # plain HTTP is dropped by the browser and every POST fails with 419.
        if [[ "$tls" != "true" && "$(env_value "$env_file" SESSION_SECURE_COOKIE)" == "true" ]]; then
            die "TRAEFIK_TLS_ENABLED=false serves plain HTTP, but SESSION_SECURE_COOKIE=true: browsers drop the cookie (419). Set SESSION_SECURE_COOKIE=false and an http:// APP_URL, or set TRAEFIK_TLS_ENABLED=true"
        fi
        if [[ "$tls" == "true" && "$(env_value "$env_file" APP_URL)" == http://* ]]; then
            die "TRAEFIK_TLS_ENABLED=true needs an https:// APP_URL, but APP_URL starts with http://"
        fi
    fi
fi

local_file="$(companion_file "$env_file" "$default_local")"
env_args=(--env-file "$env_file")
if [[ -n "$local_file" && -f "$local_file" ]]; then
    env_args+=(--env-file "$local_file")
fi

export APP_ENV_FILE="$env_file"
export APP_ENV_FILE_LOCAL="${local_file:-${default_local:-.env.local}}"
export APP_REVISION="${APP_REVISION:-$(git describe --always --dirty --abbrev=12 2>/dev/null || echo unknown)}"

case "$action" in
    preflight)
        if [[ "$traefik_mode" != "off" ]]; then
            docker network inspect "$traefik_network" >/dev/null 2>&1 \
                || die "Traefik is enabled but the external network '$traefik_network' does not exist"
        fi
        echo "compose.sh: env file $env_file, project $project, traefik $traefik_mode"
        exec docker compose "${env_args[@]}" -p "$project" "${compose_files[@]}" "${profile_args[@]}" config -q
        ;;
    rollout)
        exec docker rollout --project-name "$project" "${compose_files[@]}" "${env_args[@]}" "${profile_args[@]}" "$@"
        ;;
    *)
        exec docker compose "${env_args[@]}" -p "$project" "${compose_files[@]}" "${profile_args[@]}" "$@"
        ;;
esac
