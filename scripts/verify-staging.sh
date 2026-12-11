#!/usr/bin/env bash
# Verifies a running staging stack: every migration is applied, the staging
# seeder left its rows, the application is ready and the background services
# are up. Prints counts and names only, never credentials.
#
#   scripts/verify-staging.sh
#
# Environment: STAGING_ENV_FILE, STAGING_PROJECT, STAGING_HTTP_PORT as for compose.sh.
#   EXPECT_APP_IMAGE_ID=sha256:...  the app, scheduler and queue-worker containers have to
#                                   run exactly this image (CI: the image it built once)
# Exit codes: 0 verified, 1 a check failed, 2 the stack is not running.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

env_file="${STAGING_ENV_FILE:-.env.staging}"
compose=(bash scripts/compose.sh staging)
failures=0

ok() { echo "ok    $*"; }
bad() {
    echo "FAIL  $*" >&2
    failures=$((failures + 1))
}

running="$("${compose[@]}" ps --status running --services 2>/dev/null || true)"
for svc in app scheduler queue-worker mysql redis rabbitmq mailpit; do
    if grep -qx "$svc" <<<"$running"; then
        ok "service $svc is running"
    else
        bad "service $svc is not running"
    fi
done
grep -qx app <<<"$running" || { echo "verify-staging: the stack is not up (make staging)" >&2; exit 2; }

if [[ -n "${EXPECT_APP_IMAGE_ID:-}" ]]; then
    for svc in app scheduler queue-worker init; do
        id="$("${compose[@]}" ps --all -q "$svc" | head -n 1)"
        actual="$(docker inspect --format '{{.Image}}' "$id" 2>/dev/null || echo missing)"
        [[ "$actual" == "$EXPECT_APP_IMAGE_ID" ]] && ok "$svc runs the expected image" || bad "$svc runs $actual, expected $EXPECT_APP_IMAGE_ID"
    done
fi

# The init container ran migrate and the seeder once and has to have exited 0.
init_id="$("${compose[@]}" ps --all -q init | head -n 1)"
init_state="$(docker inspect --format '{{.State.Status}} {{.State.ExitCode}}' "$init_id" 2>/dev/null || echo missing)"
[[ "$init_state" == "exited 0" ]] && ok "init container: $init_state" || bad "init container: $init_state (expected 'exited 0')"

# Counts straight from MySQL, with the application account (the container's own environment).
sql() {
    "${compose[@]}" exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -N -B -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "$1"' sh "$1"
}

expected_migrations="$(find database/migrations -maxdepth 1 -name '*.php' | wc -l | tr -d ' ')"
applied_migrations="$(sql 'SELECT COUNT(*) FROM migrations' | tr -d '\r')"
[[ "$applied_migrations" == "$expected_migrations" ]] \
    && ok "migrations applied: $applied_migrations of $expected_migrations" \
    || bad "migrations applied: $applied_migrations, the repository has $expected_migrations"

# The seeder never deletes its rows, so both exist in any state.
seeded="$(sql "SELECT COUNT(*) FROM documents WHERE id IN ('01seed00000000000000000pdf', '01seed00000000000000000dcx')" | tr -d '\r')"
[[ "$seeded" == "2" ]] && ok "seeded documents: $seeded of 2" || bad "seeded documents: $seeded of 2"

port="${STAGING_HTTP_PORT:-$(read_var "$env_file" STAGING_HTTP_PORT)}"
port="${port:-8080}"
health="$(curl -fsS --max-time 10 "http://127.0.0.1:$port/health" 2>/dev/null || true)"
if grep -q '"status":"ok"' <<<"$health"; then
    ok "GET /health: $health"
else
    bad "GET /health did not report ok: ${health:-no answer}"
fi
curl -fsS --max-time 10 -o /dev/null "http://127.0.0.1:$port/up" && ok "GET /up" || bad "GET /up failed"

if [[ "$failures" -gt 0 ]]; then
    echo "verify-staging: $failures check(s) failed" >&2
    exit 1
fi
echo "verify-staging: all checks passed"
