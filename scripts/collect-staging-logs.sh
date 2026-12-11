#!/usr/bin/env bash
# Writes the logs of every staging service to <dir>/<service>.log with secrets
# redacted: the values of the credential variables in the env files, and
# anything that looks like a bearer token, an APP_KEY or a password=... pair.
# The environment of a container is never dumped.
#
#   scripts/collect-staging-logs.sh [dir]        (default: staging-logs)
#
# Environment: STAGING_ENV_FILE, STAGING_PROJECT as for compose.sh.
# Exit codes: 0 done (also when there is nothing to collect), 1 failure.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

dir="${1:-staging-logs}"
env_file="${STAGING_ENV_FILE:-.env.staging}"
compose=(bash scripts/compose.sh staging --test)

mkdir -p "$dir"

# sed script that replaces every secret value found in the env files.
sedfile="$(mktemp)"
trap 'rm -f "$sedfile"' EXIT
local_file="$(companion_file "$env_file" "${env_file}.local")"
for file in "$env_file" "$local_file"; do
    [[ -n "$file" && -f "$file" ]] || continue
    while IFS= read -r name; do
        value="$(read_var "$file" "$name")"
        # Short values (null, true) would blank unrelated text.
        [[ "${#value}" -ge 8 ]] || continue
        escaped="$(printf '%s' "$value" | sed -e 's/[][\\/.*^$&|]/\\&/g')"
        printf 's/%s/***/g\n' "$escaped" >>"$sedfile"
    done < <(grep -oE '^[A-Z0-9_]*(PASSWORD|SECRET|TOKEN|KEY)[A-Z0-9_]*' "$file" || true)
done
cat >>"$sedfile" <<'PATTERNS'
s/(Authorization: *)[^"\\]*/\1***/Ig
s/(APP_KEY=)[^[:space:]"]*/\1***/g
s/base64:[A-Za-z0-9+\/=]{20,}/base64:***/g
s/((pass(word)?|secret|token)["']?[=:] *["']?)[^"'&[:space:],}]+/\1***/Ig
PATTERNS

services="$("${compose[@]}" config --services 2>/dev/null || true)"
[[ -n "$services" ]] || { echo "collect-staging-logs: no services found" >&2; exit 1; }

for svc in $services; do
    out="$dir/$svc.log"
    # Containers that never existed give an empty file, not an error.
    { "${compose[@]}" logs --no-color --no-log-prefix --timestamps "$svc" 2>&1 || true; } \
        | sed -E -f "$sedfile" >"$out"
    echo "collected $out ($(wc -l <"$out" | tr -d ' ') lines)"
done
"${compose[@]}" ps --all >"$dir/ps.txt" 2>&1 || true
