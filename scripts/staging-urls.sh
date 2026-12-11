#!/usr/bin/env bash
# Prints where the staging stack can be reached.
#   scripts/staging-urls.sh <env-file>
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

env_file="${1:?usage: staging-urls.sh <env-file>}"

# A variable exported in the shell wins over the file, as in Compose.
port() {
    local name="$1" default="$2" value="${!1:-}"
    [[ -n "$value" ]] || value="$(read_var "$env_file" "$name")"
    printf '%s' "${value:-$default}"
}

echo "Application:  http://127.0.0.1:$(port STAGING_HTTP_PORT 8080)"
echo "Mailpit UI:   http://127.0.0.1:$(port MAILPIT_UI_PORT 8025)"
echo "RabbitMQ UI:  http://127.0.0.1:$(port RABBITMQ_UI_PORT 15672)"
