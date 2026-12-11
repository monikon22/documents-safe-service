#!/usr/bin/env bash
# Makes sure the environment has a Laravel APP_KEY, without ever printing it.
#
#   scripts/ensure-app-key.sh <env-file>
#
# Staging (APP_ENV_FILE_LOCAL is set in the file): the key goes to that
# git-ignored companion file, e.g. .env.staging.local, which Compose loads
# after the main file.
# Production (no companion configured): an empty "APP_KEY=" line in the env
# file itself is filled in place.
# An existing key is never replaced. Exit codes: 0 key present or created,
# 1 usage or environment problem.
set -Eeuo pipefail

env_file="${1:-}"
if [[ -z "$env_file" ]]; then
    echo "usage: ensure-app-key.sh <env-file>" >&2
    exit 1
fi
if [[ ! -f "$env_file" ]]; then
    echo "ensure-app-key: env file '$env_file' does not exist" >&2
    exit 1
fi

# shellcheck source=scripts/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

local_file="$(companion_file "$env_file")"

# Every place that may already hold a key.
for file in "$env_file" "$local_file"; do
    [[ -n "$file" && -f "$file" ]] || continue
    if [[ -n "$(read_var "$file" APP_KEY)" ]]; then
        echo "APP_KEY already set in $file"
        exit 0
    fi
done

generate_key() {
    if command -v openssl >/dev/null 2>&1; then
        printf 'base64:%s' "$(openssl rand -base64 32)"
    else
        printf 'base64:%s' "$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
    fi
}

key="$(generate_key)"

if [[ -n "$local_file" ]]; then
    # Staging: a new companion file, mode 600.
    (umask 077 && printf 'APP_KEY=%s\n' "$key" >"$local_file")
    echo "APP_KEY generated into $local_file"
else
    # Production: fill the empty placeholder in place.
    if ! grep -qE '^APP_KEY=\s*$' "$env_file"; then
        echo "ensure-app-key: $env_file has no empty 'APP_KEY=' line to fill" >&2
        exit 1
    fi
    tmp="$(mktemp "$(dirname "$env_file")/.env.XXXXXX")"
    trap 'rm -f "$tmp"' EXIT
    cp -p "$env_file" "$tmp"
    awk -v key="$key" '!done && /^APP_KEY=[[:space:]]*$/ { print "APP_KEY=" key; done = 1; next } { print }' "$env_file" >"$tmp"
    mv "$tmp" "$env_file"
    trap - EXIT
    echo "APP_KEY generated into $env_file"
fi
