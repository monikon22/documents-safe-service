#!/usr/bin/env bash
# Runs docker compose for one environment with the right env files, project
# name and compose files.
#
#   scripts/compose.sh staging    [--test] <docker compose args...>
#   scripts/compose.sh production          <docker compose args...>
#
# Environment overrides (the Makefile forwards its variables):
#   STAGING_ENV_FILE (.env.staging)  STAGING_PROJECT (documents-safe-staging)
#   PROD_ENV_FILE    (.env)          PROD_PROJECT    (documents-safe)
#   IMAGE_TAG, APP_REVISION, APP_VERSION   beat the values in the env file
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

# Names only, never values.
for name in APP_IMAGE IMAGE_TAG; do
    if [[ -z "$(read_var "$env_file" "$name")" && -z "${!name:-}" ]]; then
        die "$name is empty in $env_file"
    fi
done
if [[ "$target" == "production" ]]; then
    placeholders="$({ grep -E '^[A-Z0-9_]+=.*CHANGE_ME' "$env_file" || true; } | cut -d= -f1 | tr '\n' ' ')"
    [[ -z "$placeholders" ]] || die "placeholders left in $env_file: $placeholders"
fi

local_file="$(companion_file "$env_file" "$default_local")"
env_args=(--env-file "$env_file")
if [[ -n "$local_file" && -f "$local_file" ]]; then
    env_args+=(--env-file "$local_file")
fi

export APP_ENV_FILE="$env_file"
export APP_ENV_FILE_LOCAL="${local_file:-${default_local:-.env.local}}"
export APP_REVISION="${APP_REVISION:-$(git describe --always --dirty --abbrev=12 2>/dev/null || echo unknown)}"

exec docker compose "${env_args[@]}" -p "$project" "${compose_files[@]}" "${profile_args[@]}" "$@"
