#!/usr/bin/env bash
# Rollout smoke test: a release goes live under continuous traffic.
#
#   make smoke-rollout        (or: bash scripts/smoke-rollout.sh)
#
# What it does, in one throwaway Compose project (documents-safe-smoke) behind
# a local Traefik on 127.0.0.1:18081:
#   1. builds two application images whose hashed frontend assets differ
#      (smoke-a, and smoke-b from a temporary copy of the tree with one extra
#      CSS rule, so the production Dockerfile needs no test hooks) and
#      smoke-broken (smoke-b that starts but never serves /health);
#   2. deploys smoke-a with scripts/deploy.sh;
#   3. starts continuous traffic: pages, /up, the hashed CSS/JS named by the
#      HTML just fetched, fast multipart uploads of the sample PDF (session
#      cookie + CSRF token) and a slow upload that spans the container switch;
#   4. deploys smoke-b while the traffic runs and checks: no failed request, no
#      502/503/connection error, every upload 201, old and new hashed assets
#      both served, uploaded files still listed;
#   5. the failed-readiness scenario: deploys smoke-broken under traffic. The
#      deployment must exit 9 and smoke-b must keep serving without a failure.
#
# Only things named documents-safe-smoke* are created or removed. Needs Docker,
# Compose v2, curl, flock, GNU tar and about 10 minutes (the first image build
# is slow). Exit code 0 means every check passed.
#
# Environment: SMOKE_KEEP=1 leaves the stack and the work directory in place,
# SMOKE_REPORT=<file> also writes the summary there, SMOKE_PORT (18081).
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

project="documents-safe-smoke"
edge_network="documents-safe-smoke-edge"
image="documents-safe-smoke-app"
env_file="tests/deploy/.env.smoke"
traefik_file="tests/deploy/docker-compose.traefik.yml"
port="${SMOKE_PORT:-18081}"
host="smoke.localhost"
base="http://$host:$port"

work="$(mktemp -d)"
state_dir="$work/state"
stop_flag="$work/stop"
traffic_pids=()
failures=()
report_lines=()

log() { printf '%s smoke: %s\n' "$(date -u +%H:%M:%S)" "$*"; }
say() { report_lines+=("$*"); printf '%s\n' "$*"; }
die() { printf 'smoke: ERROR: %s\n' "$*" >&2; exit 2; }
fail() {
    failures+=("$*")
    printf 'smoke: FAIL: %s\n' "$*" >&2
}
pass() { say "  ok   $*"; }
eq() { [[ "$1" == "$2" ]]; }
ne() { [[ "$1" != "$2" ]]; }
ge() { [[ "$1" -ge "$2" ]]; }
check() { # check <description> <command...>
    local desc="$1"
    shift
    if "$@"; then pass "$desc"; else fail "$desc"; fi
}

export PROD_ENV_FILE="$env_file" PROD_PROJECT="$project" DEPLOY_STATE_DIR="$state_dir" SKIP_PULL=1
# Smoke-sized timeouts; the failed-readiness run waits for its own timeout.
export ROLLOUT_TIMEOUT="${ROLLOUT_TIMEOUT:-60}" READY_TIMEOUT="${READY_TIMEOUT:-90}"

compose() { bash scripts/compose.sh production "$@"; }
cur() { curl --silent --show-error --max-time 30 --resolve "$host:$port:127.0.0.1" "$@"; }

# --- teardown (also run before the test, in case a previous run was killed) -----

teardown() {
    log "removing the smoke project, Traefik, network and images"
    # Compose refuses to touch a project whose external network is missing.
    docker network create "$edge_network" >/dev/null 2>&1 || true
    IMAGE_TAG=smoke-a compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    docker compose -f "$traefik_file" down --volumes --remove-orphans >/dev/null 2>&1 || true
    docker network rm "$edge_network" >/dev/null 2>&1 || true
    local tag
    for tag in smoke-a smoke-b smoke-broken; do
        docker image rm "$image:$tag" >/dev/null 2>&1 || true
    done
    rm -f tests/deploy/.env.smoke.local
}

cleanup() {
    local rc=$?
    trap - EXIT
    : >"$stop_flag"
    local pid
    for pid in "${traffic_pids[@]}"; do kill "$pid" 2>/dev/null || true; done
    if [[ "${SMOKE_KEEP:-0}" == "1" ]]; then
        log "SMOKE_KEEP=1: stack and $work are left in place (remove with: docker compose -p $project down -v)"
    else
        teardown
        rm -rf "$work"
    fi
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

# --- preconditions ---------------------------------------------------------------------

for tool in docker curl flock tar git awk; do
    command -v "$tool" >/dev/null 2>&1 || die "'$tool' is required"
done
docker info >/dev/null 2>&1 || die "the Docker daemon is not reachable"

bash scripts/install-docker-rollout.sh >/dev/null
# A Traefik left by a killed run would hold the port.
teardown
if (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null; then
    die "port $port is already in use (SMOKE_PORT picks another one)"
fi
bash scripts/ensure-app-key.sh "$env_file" >/dev/null
cp tests/Fixtures/files/sample.pdf "$work/sample.pdf"

# --- 1. images -------------------------------------------------------------------------------

# A copy of the working tree (tracked and untracked, not ignored files).
snapshot() { # snapshot <dir>
    mkdir -p "$1"
    if git rev-parse --git-dir >/dev/null 2>&1; then
        git ls-files -z --cached --others --exclude-standard --deduplicate \
            | tar --null --ignore-failed-read --files-from=- -cf - | tar -xf - -C "$1"
    else
        # A worktree created on Windows has a .git file WSL's git cannot read:
        # copy the tree without the big generated directories; .dockerignore
        # still filters the build context.
        tar --exclude=./.git --exclude=./.claude --exclude=./.deploy --exclude=./vendor \
            --exclude=./node_modules --exclude=./public/build --exclude='./storage/logs/*' \
            --exclude='./storage/framework/*/*' -cf - . | tar -xf - -C "$1"
    fi
}

log "building $image:smoke-a and :smoke-b (the first build is slow)"
snapshot "$work/src-a"
docker build --quiet --target app --build-arg APP_REVISION=smoke-a --build-arg APP_VERSION=smoke-a \
    --tag "$image:smoke-a" "$work/src-a" >/dev/null
cp -a "$work/src-a" "$work/src-b"
printf '\n/* smoke-b: changes the content hash of the stylesheet */\n.smoke-b-marker { outline: 1px solid #bbb; }\n' \
    >>"$work/src-b/resources/css/app.css"
docker build --quiet --target app --build-arg APP_REVISION=smoke-b --build-arg APP_VERSION=smoke-b \
    --tag "$image:smoke-b" "$work/src-b" >/dev/null
mkdir -p "$work/empty"
docker build --quiet -f tests/deploy/Dockerfile.broken --build-arg "BASE_IMAGE=$image:smoke-b" \
    --build-arg APP_VERSION=smoke-broken --tag "$image:smoke-broken" "$work/empty" >/dev/null
rm -rf "$work/src-a" "$work/src-b"

# --- 2. Traefik and release A ---------------------------------------------------------------

log "starting the local Traefik on 127.0.0.1:$port"
docker network create "$edge_network" >/dev/null
docker compose -f "$traefik_file" up -d --wait >/dev/null

now() { date +%s.%N; }
deploy() { # deploy <tag> <log>; sets deploy_rc, deploy_start, deploy_end
    deploy_start="$(now)"
    deploy_rc=0
    bash scripts/deploy.sh "$1" 2>&1 | tee "$2" || deploy_rc="${PIPESTATUS[0]}"
    deploy_end="$(now)"
}
wait_for() { # wait_for <seconds> <command...>
    local limit="$1" t=0
    shift
    until "$@"; do
        t=$((t + 1))
        [[ "$t" -le "$limit" ]] || return 1
        sleep 1
    done
}
route_ok() { [[ "$(cur --output /dev/null --write-out '%{http_code}' "$base/up" || true)" == "200" ]]; }

log "deploying smoke-a"
deploy smoke-a "$work/deploy-a.log"
[[ "$deploy_rc" -eq 0 ]] || die "the first deployment (smoke-a) failed with exit $deploy_rc"
wait_for 60 route_ok || die "Traefik does not route to smoke-a"

# --- traffic ------------------------------------------------------------------------------------

# http <kind> <log> <body> <curl args...>: one request, one record
# "<epoch> <kind> <status> <seconds>". Status 000 means curl failed.
http() {
    local kind="$1" logfile="$2" body="$3" meta code secs
    shift 3
    meta="$(cur --max-time 60 --output "$body" --write-out '%{http_code} %{time_total}' "$@" 2>>"$logfile.err" || true)"
    code="${meta%% *}"
    secs="${meta##* }"
    [[ "$code" =~ ^[0-9]{3}$ ]] || { code=000; secs=0; }
    printf '%s %s %s %s\n' "$(now)" "$kind" "$code" "$secs" >>"$logfile"
    last_code="$code"
}

pages_loop() { # pages_loop <dir>
    local d="$1" body="$1/pages.body"
    while [[ ! -e "$stop_flag" ]]; do
        http page "$d/pages.log" "$body" "$base/"
        http up "$d/pages.log" "$body" "$base/up"
        http documents "$d/pages.log" "$body" "$base/documents"
        sleep 0.2
    done
}

assets_loop() { # fetches the CSS/JS the page it just got refers to
    local d="$1" html="$1/assets.html" body="$1/assets.body" path
    while [[ ! -e "$stop_flag" ]]; do
        http html "$d/assets.log" "$html" "$base/"
        if [[ "$last_code" == "200" ]]; then
            for path in $(grep -oE '/build/assets/[A-Za-z0-9._-]+\.(css|js)' "$html" | sort -u || true); do
                http asset "$d/assets.log" "$body" "$base$path"
                printf '%s\n' "$path" >>"$d/assets.seen"
            done
        fi
        sleep 0.3
    done
}

uploads_loop() { # uploads_loop <dir> <name> <pause> [curl rate limit]
    local d="$1" name="$2" pause="$3" rate="${4:-}" jar="$1/$2.jar" html="$1/$2.html" body="$1/$2.body" token id
    local extra=()
    [[ -z "$rate" ]] || extra=(--limit-rate "$rate")
    while [[ ! -e "$stop_flag" ]]; do
        http "page-$name" "$d/$name.log" "$html" --cookie "$jar" --cookie-jar "$jar" "$base/"
        token="$(grep -oE 'name="csrf-token" content="[^"]+"' "$html" | head -n 1 | sed -E 's/.*content="([^"]+)"/\1/' || true)"
        if [[ -n "$token" ]]; then
            http "upload-$name" "$d/$name.log" "$body" --cookie "$jar" --cookie-jar "$jar" \
                --header "X-CSRF-TOKEN: $token" --header 'Accept: application/json' \
                "${extra[@]}" --form "file=@$work/sample.pdf;type=application/pdf" "$base/api/documents"
            if [[ "$last_code" == "201" ]]; then
                id="$(grep -oiE '"id":"[0-9a-z]{26}"' "$body" | head -n 1 | cut -d'"' -f4 || true)"
                [[ -z "$id" ]] || printf '%s\n' "$id" >>"$d/uploaded.ids"
            fi
        elif [[ "$last_code" == "200" ]]; then
            printf '%s upload-%s 000 0\n' "$(now)" "$name" >>"$d/$name.log" # page without a CSRF token
        fi
        sleep "$pause"
    done
}

start_traffic() { # start_traffic <dir>
    local d="$1"
    mkdir -p "$d"
    rm -f "$stop_flag"
    traffic_pids=()
    (set +e; pages_loop "$d") &
    traffic_pids+=("$!")
    (set +e; assets_loop "$d") &
    traffic_pids+=("$!")
    (set +e; uploads_loop "$d" fast 0.4) &
    traffic_pids+=("$!")
    # ~800 bytes at 60 B/s: the request is in flight for more than ten seconds.
    (set +e; uploads_loop "$d" slow 0.2 60) &
    traffic_pids+=("$!")
}

stop_traffic() {
    : >"$stop_flag"
    local pid
    for pid in "${traffic_pids[@]}"; do wait "$pid" || true; done
    traffic_pids=()
    rm -f "$stop_flag"
}

# --- analysis helpers ---------------------------------------------------------------------------

records() { cat "$1"/*.log 2>/dev/null; } # records <traffic dir>

histogram() { # histogram <dir>: requests per "kind status", then the slowest request per kind
    records "$1" | awk '{ c[$2 " " $3]++ } END { for (k in c) printf "      %-22s %6d\n", k, c[k] }' | sort
    records "$1" | awk '{ if ($4 + 0 > m[$2]) m[$2] = $4 + 0 } END { for (k in m) printf "      slowest %-14s %6.2fs\n", k, m[k] }' | sort
}
count_bad() { # requests that did not get the expected status (201 uploads, 200 the rest)
    records "$1" | awk '{ e = ($2 ~ /^upload-/) ? "201" : "200"; if ($3 != e) b++ } END { print b + 0 }'
}
count_status() { # count_status <dir> <awk condition on $3>
    records "$1" | awk -v pat="$2" '$3 ~ pat { n++ } END { print n + 0 }'
}
count_between() { # count_between <dir> <from> <to>
    records "$1" | awk -v a="$2" -v b="$3" '$1 >= a && $1 <= b { n++ } END { print n + 0 }'
}
count_before() { records "$1" | awk -v a="$2" '$1 < a { n++ } END { print n + 0 }'; }
count_after() { records "$1" | awk -v a="$2" '$1 > a { n++ } END { print n + 0 }'; }
count_window_kind() { # count_window_kind <dir> <kind regex> <status regex> <from> <to>
    records "$1" | awk -v k="$2" -v s="^$3\$" -v a="$4" -v b="$5" '$2 ~ k && $3 ~ s && $1 >= a && $1 <= b { n++ } END { print n + 0 }'
}
# Slow requests that started before <from> and finished inside the window: the
# switch happened while they were in flight. A record's time is its end.
count_spanning() { # count_spanning <dir> <kind regex> <from> <to>
    records "$1" | awk -v k="$2" -v a="$3" -v b="$4" '$2 ~ k && $3 == "201" && $1 - $4 < b && $1 >= a { n++ } END { print n + 0 }'
}
count_kind() { records "$1" | awk -v k="$2" -v s="^$3\$" '$2 ~ k && $3 ~ s { n++ } END { print n + 0 }'; } # status is a regex

first_css() {
    local html
    html="$(cur "$base/" || true)"
    grep -oE '/build/assets/[A-Za-z0-9._-]+\.css' <<<"$html" | head -n 1 || true
}
status_of() { cur --output /dev/null --write-out '%{http_code}' "$1" || true; }
svc_ids() { compose ps -a --quiet "$1"; }
svc_image() { docker inspect --format '{{.Config.Image}}' "$(svc_ids "$1" | head -n 1)"; }
running_app_ids() { compose ps --quiet app | sort; }

# Every document id the test uploaded must be in the listing.
all_listed_ids() {
    local page=1 last=1 json
    while [[ "$page" -le "$last" ]]; do
        json="$(cur "$base/api/documents?page=$page")"
        grep -oiE '"id":"[0-9a-z]{26}"' <<<"$json" | cut -d'"' -f4 || true
        last="$(grep -oE '"last_page":[0-9]+' <<<"$json" | head -n 1 | cut -d: -f2 || true)"
        last="${last:-1}"
        page=$((page + 1))
    done
}
uploaded_count() { sort -u "$1/uploaded.ids" 2>/dev/null | wc -l | tr -d ' '; }
uploaded_total() { cat "$work"/traffic-*/uploaded.ids 2>/dev/null | sort -u | wc -l | tr -d ' '; }
listed_total() { all_listed_ids | sort -u | wc -l | tr -d ' '; }
missing_uploads() { # ids that were created (201) but are not listed
    local listed="$work/listed.ids"
    all_listed_ids | sort -u >"$listed"
    if [[ "$(uploaded_total)" -eq 0 ]]; then
        echo "no uploaded document id was recorded"
        return 0
    fi
    cat "$work"/traffic-*/uploaded.ids | sort -u | comm -23 - "$listed"
}

# Traefik's own view since <epoch>: how many 502/503/504 it answered. Prints
# "unreadable" when its access log shows no successful request at all, so an
# empty log can never pass for zero errors.
traefik_5xx() {
    local id log
    id="$(docker compose -f "$traefik_file" ps --quiet traefik || true)"
    log="$({ [[ -z "$id" ]] || docker logs --since "$1" "$id" 2>&1; } || true)"
    if ! grep -qE '"DownstreamStatus":200' <<<"$log"; then
        echo unreadable
        return 0
    fi
    grep -cE '"DownstreamStatus":50[234]' <<<"$log" || true
}

describe_failure() {
    echo "----- docker compose ps -----" >&2
    compose ps --all >&2 || true
    echo "----- last app logs -----" >&2
    compose logs --tail=30 app >&2 || true
}

# --- 3. scenario one: release B under traffic --------------------------------------------------

say "Rollout smoke test: smoke-a -> smoke-b, then smoke-broken"
a_css="$(first_css || true)"
[[ -n "$a_css" ]] || die "the smoke-a page names no stylesheet"
ids_a="$(running_app_ids)"

dir1="$work/traffic-b"
log "traffic on, 8s baseline, then deploying smoke-b"
start_traffic "$dir1"
sleep 8
t_pre="$(now)"
deploy smoke-b "$work/deploy-b.log"
t_start="$deploy_start"
t_end="$deploy_end"
sleep 15
stop_traffic
log "traffic stopped"

say ""
say "Scenario 1: deploy smoke-b under traffic (deploy took $(awk -v a="$t_start" -v b="$t_end" 'BEGIN { printf "%.0f", b - a }')s)"
b_css="$(first_css || true)"
check "deploy.sh exited 0" eq "$deploy_rc" 0
check "requests before the rollout ($(count_before "$dir1" "$t_start"))" ge "$(count_before "$dir1" "$t_start")" 20
check "requests during the rollout ($(count_between "$dir1" "$t_start" "$t_end"))" ge "$(count_between "$dir1" "$t_start" "$t_end")" 20
check "requests after the rollout ($(count_after "$dir1" "$t_end"))" ge "$(count_after "$dir1" "$t_end")" 20
check "no failed request ($(count_bad "$dir1") of $(records "$dir1" | wc -l | tr -d ' '))" eq "$(count_bad "$dir1")" 0
check "no 502/503/504/connection error" eq "$(count_status "$dir1" '^(502|503|504|000)$')" 0
check "Traefik itself answered no 502/503/504" eq "$(traefik_5xx "$t_pre")" 0
check "uploads answered 201 during the rollout ($(count_window_kind "$dir1" '^upload-' 201 "$t_start" "$t_end"))" \
    ge "$(count_window_kind "$dir1" '^upload-' 201 "$t_start" "$t_end")" 10
check "no upload failed in the whole run (201: $(count_kind "$dir1" '^upload-' 201), all uploads: $(count_kind "$dir1" '^upload-' '.*'))" \
    eq "$(count_kind "$dir1" '^upload-' 201)" "$(count_kind "$dir1" '^upload-' '.*')"
check "slow uploads in flight during the switch finished with 201 ($(count_spanning "$dir1" '^upload-slow$' "$t_start" "$t_end"))" \
    ge "$(count_spanning "$dir1" '^upload-slow$' "$t_start" "$t_end")" 1
check "every 201 upload returned a document id" eq "$(uploaded_count "$dir1")" "$(count_kind "$dir1" '^upload-' 201)"
check "the stylesheet differs between the releases" ne "$a_css" "$b_css"
check "pages referred to the old stylesheet during the test" ge "$(grep -cxF "$a_css" "$dir1/assets.seen" || true)" 1
check "pages referred to the new stylesheet during the test" ge "$(grep -cxF "$b_css" "$dir1/assets.seen" || true)" 1
check "the old stylesheet is still served after the rollout" eq "$(status_of "$base$a_css")" 200
check "the new stylesheet is served" eq "$(status_of "$base$b_css")" 200
check "app runs smoke-b" eq "$(svc_image app)" "$image:smoke-b"
check "the old app containers are gone" eq "$(running_app_ids | comm -12 - <(printf '%s\n' "$ids_a") | wc -l | tr -d ' ')" 0
check "scheduler runs smoke-b" eq "$(svc_image scheduler)" "$image:smoke-b"
check "queue-worker runs smoke-b" eq "$(svc_image queue-worker)" "$image:smoke-b"
check "the deployed release is recorded (smoke-b)" eq "$(cat "$state_dir/current")" smoke-b
check "previously uploaded files are still listed ($(uploaded_total) checked)" eq "$(missing_uploads)" ""
check "the listing returned the uploaded documents" ge "$(listed_total)" "$(uploaded_total)"
while IFS= read -r line; do say "$line"; done < <(histogram "$dir1")

# --- 4. scenario two: a release that never becomes ready ---------------------------------------

ids_b="$(running_app_ids)"
dir2="$work/traffic-broken"
log "traffic on, 8s baseline, then deploying smoke-broken (expected to fail)"
start_traffic "$dir2"
sleep 8
t_pre2="$(now)"
deploy smoke-broken "$work/deploy-broken.log"
t_start2="$deploy_start"
t_end2="$deploy_end"
sleep 10
stop_traffic

say ""
say "Scenario 2: deploy smoke-broken (never healthy) under traffic (took $(awk -v a="$t_start2" -v b="$t_end2" 'BEGIN { printf "%.0f", b - a }')s)"
check "deploy.sh exited 9 (rollout failed, old release kept)" eq "$deploy_rc" 9
check "requests before the failed rollout ($(count_before "$dir2" "$t_start2"))" ge "$(count_before "$dir2" "$t_start2")" 20
check "requests during the failed rollout ($(count_between "$dir2" "$t_start2" "$t_end2"))" ge "$(count_between "$dir2" "$t_start2" "$t_end2")" 20
check "requests after the failed rollout ($(count_after "$dir2" "$t_end2"))" ge "$(count_after "$dir2" "$t_end2")" 10
check "no failed request ($(count_bad "$dir2") of $(records "$dir2" | wc -l | tr -d ' '))" eq "$(count_bad "$dir2")" 0
check "no 502/503/504/connection error" eq "$(count_status "$dir2" '^(502|503|504|000)$')" 0
check "Traefik itself answered no 502/503/504" eq "$(traefik_5xx "$t_pre2")" 0
check "the smoke-b containers are the ones still running" eq "$(running_app_ids)" "$ids_b"
check "no smoke-broken container is left" \
    eq "$(docker ps -a --filter "label=com.docker.compose.project=$project" --format '{{.Image}}' | grep -c 'smoke-broken' || true)" 0
check "scheduler was not touched (still smoke-b)" eq "$(svc_image scheduler)" "$image:smoke-b"
check "queue-worker was not touched (still smoke-b)" eq "$(svc_image queue-worker)" "$image:smoke-b"
check "the recorded release is still smoke-b" eq "$(cat "$state_dir/current")" smoke-b
check "the page still names the smoke-b stylesheet" eq "$(first_css || true)" "$b_css"
check "uploaded files are still listed ($(uploaded_total) checked)" eq "$(missing_uploads)" ""
check "uploads kept working during the failed rollout ($(count_window_kind "$dir2" '^upload-' 201 "$t_start2" "$t_end2"))" \
    ge "$(count_window_kind "$dir2" '^upload-' 201 "$t_start2" "$t_end2")" 10
check "no upload failed in the whole run" eq "$(count_kind "$dir2" '^upload-' 201)" "$(count_kind "$dir2" '^upload-' '.*')"
while IFS= read -r line; do say "$line"; done < <(histogram "$dir2")

# --- result ----------------------------------------------------------------------------------------------

say ""
say "Release log:"
while IFS= read -r line; do say "  $line"; done <"$state_dir/releases.log"

if [[ -n "${SMOKE_REPORT:-}" ]]; then
    printf '%s\n' "${report_lines[@]}" >"$SMOKE_REPORT"
fi

if [[ "${#failures[@]}" -gt 0 ]]; then
    describe_failure
    printf 'smoke: %d check(s) failed\n' "${#failures[@]}" >&2
    exit 1
fi
say ""
say "SMOKE TEST PASSED"
