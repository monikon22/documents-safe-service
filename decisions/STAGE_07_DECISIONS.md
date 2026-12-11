# Stage 07: Production deployment (draft)

Phase 1 was authoring and static validation; phase 2 ran `make smoke-rollout` and it passed (see "Phase 2 results").

## Implemented functionality

- **Traefik overrides** (labels on `app` only, no Nginx, Traefik routes straight to FrankenPHP on 8000): `docker-compose.traefik.yml` (HTTP; `traefik.enable`, router `${TRAEFIK_ROUTER_NAME}`, rule ``Host(`${TRAEFIK_DOMAIN}`)``, entrypoints, service port 8000, `traefik.docker.network`, `app` joins the external network `${TRAEFIK_NETWORK}`), `docker-compose.traefik-tls.yml` (`tls=true`), `docker-compose.traefik-acme.yml` (`tls.certresolver`).
- **Override selection in `scripts/compose.sh`** (production only). `TRAEFIK_ENABLED`, `TRAEFIK_TLS_ENABLED`, `TRAEFIK_CERT_RESOLVER` come from the shell first, then from the env file; only names are ever printed. Two new actions: `--preflight` (validates, checks that the external network exists, prints the mode) and `--rollout <args>` (runs `docker rollout` with the same project, `-f` list, `--env-file` list and exported variables).
- **`scripts/install-docker-rollout.sh`**: wowu/docker-rollout `v0.14` from the tagged raw URL, SHA-256 pinned, idempotent, prints the installed version.
- **`scripts/deploy.sh`**: MAIN_PROMPT 9.3 steps 1 to 10 (see the header of the script for the exit codes). **`scripts/rollback.sh`**: the same procedure through `deploy.sh --rollback <tag>`.
- **Makefile**: `install-rollout`, `production-key`, `production`, `production-deploy`, `production-rollback`, `production-pull`, `production-stop`, `production-logs`, `production-status`, `production-migrate`, `smoke-rollout`.
- **Smoke test**: `scripts/smoke-rollout.sh` and `tests/deploy/` (`docker-compose.traefik.yml` with `traefik:v3.8.2` on `127.0.0.1:18081`, `.env.smoke`, `Dockerfile.broken`).

## Decisions and rationale

### Traefik modes

| Env file | Compose files added to `docker-compose.yml` |
|---|---|
| `TRAEFIK_ENABLED=false` (default) | none (no external network needed) |
| `true`, TLS off | `traefik` |
| `true`, `TRAEFIK_TLS_ENABLED=true`, no resolver | `traefik`, `traefik-tls` |
| `true`, TLS on, `TRAEFIK_CERT_RESOLVER=<name>` | `traefik`, `traefik-tls`, `traefik-acme` |

Compose cannot switch labels on a variable, so each mode is a file and the script appends exactly the files the env file asks for. No `${VAR:+...}` or `${VAR-...}` conditionals. A resolver without `TRAEFIK_TLS_ENABLED=true`, or a `TRAEFIK_*_ENABLED` value other than `true`/`false`, stops with a message instead of being ignored. Labels use the list form (`"key=value"`) because the keys contain the router name; Compose merges the lists of the three files into one label map (checked with `config`). Without the override there is no `traefik` network and no label.

### Why Traefik drops a draining container (the rollout depends on it)

The Docker provider ignores containers whose Docker health status is not `healthy`. From `pkg/provider/docker/config.go` in `traefik/traefik` (read through Context7, master branch; to be confirmed against `traefik:v3.8.2` by the smoke test):

```go
if !p.AllowEmptyServices && container.Health != "" && container.Health != containertypes.Healthy {
    logger.Debug().Msg("Filtering unhealthy or starting container")
    return false
}
```

`buildServiceConfiguration` likewise adds no server for a container whose status is not running or whose health is not healthy. Consequences used here: a new container is never routed while `starting`; an old container leaves the rotation as soon as its health check fails. `providers.docker.allowEmptyServices=true` only keeps the (empty) service and router definition; the unhealthy server is still left out. Traefik watches Docker events (`providers.docker.watch` defaults to true) and applies changes after `providersThrottleDuration` (2 s). Operators must not set `allowEmptyServices` expecting unhealthy containers to stay routed, and must not turn `watch` off.

### Profiles

`COMPOSE_PROFILES=internal-dbs` in the env file is read by Compose itself from `--env-file` (verified: `config --services` lists `mysql` and `redis` with it and omits them without). `compose.sh` therefore passes no `--profile` for production, and `docker rollout`, which calls `docker compose ... --env-file`, sees the same services. Staging keeps its explicit `--profile internal-dbs`.

### Release tag handling

- Sources, in order: `deploy.sh <tag>` / `TAG=`, exported `IMAGE_TAG`, the release recorded in `.deploy/current`, `IMAGE_TAG` in the env file. A rollback always needs an explicit tag. `latest` is refused.
- `compose.sh production` uses `IMAGE_TAG` from the shell, else `.deploy/current`, else the env file. Routine commands (`status`, `logs`, `migrate`, `pull`) therefore act on what is deployed. The `CHANGE_ME` placeholder check skips `IMAGE_TAG` only when a tag is exported or recorded.
- `DEPLOY_STATE_DIR` (default `.deploy`) holds `deploy.lock`, `current` (one line: the tag) and `releases.log` (`<UTC time> action=deploy|rollback tag=… revision=… version=… previous=…`). The smoke test uses a temporary directory so it never touches the real record.

### Image belongs to the release (step 4)

After the pull, the labels `org.opencontainers.image.version` and `.revision` must match the tag:

1. the version label equals the tag (a leading `v` is ignored on both sides; `dev` never counts), or
2. the tag is a commit SHA (7 to 64 hex characters, optionally written `sha-<hex>`) and the revision label starts with it.

Branch tags such as `main` and `latest` are not releases and are rejected. `EXPECT_REVISION=<sha>` adds a second, explicit check. **For Stage 08:** the publish job must set the version label to the semver or `sha-…` tag it pushes, and the revision label to the full commit SHA (docker/metadata-action does this by default).

### Rollout mechanics (docker-rollout v0.14, read from the pinned script)

- `scale app=2N --no-recreate` creates the new containers from the new image (Compose config already points at `IMAGE_TAG`), then it waits for `.State.Health.Status` to be `healthy` for all new containers (`--timeout`). On timeout it stops and removes the new containers and exits 1; the old ones were never touched. `deploy.sh` then also removes any new `app` container the plugin left (for example after a failed `scale`), but only while an old container is still healthy, and exits 9.
- `--wait-after-healthy 5` gives Traefik time to learn about the new containers before the old ones start draining.
- `--pre-stop-hook "touch /tmp/drain && sleep N"` runs in every old container (`docker exec`). The app health check fails while `/tmp/drain` exists (`docker-compose.yml`), so the container turns unhealthy after `retries` failed checks and Traefik removes it; only then does the plugin `docker stop` it (SIGTERM, Caddy `grace_period 25s`, `stop_grace_period 35s`).
- **Drain arithmetic.** The health check is now `interval 5s, timeout 3s, retries 3` (was 10 s / 5 s / 3). The old container is unhealthy after at most 5 x 3 + 3 = 18 s; `N` is that plus a 10 s margin = **28 s** by default, `DRAIN_SECONDS` overrides it. `deploy.sh` reads interval, retries and timeout from the first old container, so a container created from an earlier compose file (10 s interval) gets 10 x 3 + 5 + 10 = 45 s. Requests already running are not cut off by the pause: they continue during it and during the stop, up to 28 s + 25 s (Caddy grace) = 53 s. Longer requests (the Caddy write timeout is 2 min) are cut at the end of the Caddy grace period.
- Migrations run before the rollout in a one-off container (`run --rm --no-deps -T -e ASSET_SYNC=false app php artisan migrate --force`). The old release keeps serving during them, so migrations must be backward compatible. If they fail nothing is rolled out (exit 8).
- Assets: new containers publish their hashed files into the shared `static-assets` volume before they turn healthy (Stage 02), so Traefik can send an asset request from a page of either release to either container.
- Background services: `up -d --no-deps --force-recreate scheduler queue-worker`. Compose stops the old container (SIGTERM, then `stop_grace_period`) before it creates the new one, so two schedulers never overlap; Redis locks in the scheduled tasks cover work that outlives the stop. The worker finishes its job (70 s grace) or the broker redelivers it.
- Readiness (step 10): up to `READY_TIMEOUT` seconds, two consecutive clean passes: every `app`, `scheduler`, `queue-worker` and infra container is `running`, healthy where a health check exists, the three PHP services run exactly `${APP_IMAGE}:${TAG}` (compared by `Config.Image`, not by image ID, which differs between image stores), and `curl /health` succeeds inside each `app` container.
- The failure of step 10 (exit 11) leaves the new release running; the message points to `make production-rollback`.

### Healthcheck change affects staging too

`docker-compose.yml` is shared, so staging's `app` also checks every 5 s now (was 10 s, timeout 5 s to 3 s). Staging gets healthy sooner; the extra load is one local `curl` every 5 s. `start_period` and `retries` are unchanged.

### Rollback and schema

`make production-rollback TAG=<tag>` pulls the immutable image, verifies it, rolls over, verifies, and records `action=rollback`. The database is never rolled back. This works when every migration since `<tag>` was backward compatible (expand and contract: add nullable columns or new tables first, deploy code that writes both, drop or rename only in a later release once no running version reads the old shape). It needs manual intervention when a release dropped or renamed a column or table the older code uses, changed a type or constraint the older code violates, or backfilled data in a way the older code misreads: restore the schema from a backup or ship a corrective forward migration, then roll back. Destructive migrations are not part of a routine deployment.

### Smoke test design

- Two images, no test hooks in the Dockerfile: A is built from a snapshot of the working tree (`git ls-files --cached --others --exclude-standard`), B from a copy of it with one extra CSS rule, which changes the Vite content hash of the stylesheet. `smoke-broken` is `FROM smoke-b` with `CMD ["sleep","3600"]` and matching labels, so it passes the pull/label/migration steps and fails only at readiness.
- Project `documents-safe-smoke` (`internal-dbs`, `TRAEFIK_ENABLED=true`, network `documents-safe-smoke-edge`, fixed throwaway credentials in `tests/deploy/.env.smoke`; the `APP_KEY` is generated into the ignored `.env.smoke.local`), Traefik project `documents-safe-smoke-traefik` on `127.0.0.1:18081`, host name `smoke.localhost` through `curl --resolve`. `.dockerignore` already excludes `tests/deploy`.
- Traffic loops (plain curl, one record per request: epoch, kind, status, seconds): pages (`/`, `/up`, `/documents`), assets (the CSS/JS named by the HTML it just fetched), fast uploads (GET page for session cookie and CSRF token, multipart POST of `sample.pdf`, 201 expected), slow uploads (`--limit-rate 60`, in flight for more than ten seconds so one spans the container switch). Loops stop through a flag file and finish their current request.
- Assertions: no request with an unexpected status, no 502/503/504/000, Traefik's own access log shows no 502/503/504 (and has successful requests, so an empty log cannot pass), at least ten 201 uploads inside the rollout window and at least one slow upload overlapping it, both stylesheets seen in pages and both served after the rollout, app/scheduler/queue-worker on smoke-b, old container IDs gone, `.deploy/current` is smoke-b, every uploaded document id is still in the listing (the check fails if no id was recorded). Scenario 2: exit code 9, same app container IDs, no broken container left, scheduler/worker untouched, record unchanged, zero failed requests.
- Cleanup (trap): only `documents-safe-smoke*` objects, the three image tags and `.env.smoke.local`. `SMOKE_KEEP=1` keeps everything. A leftover of a killed run is removed at the start.

### Not decided here

Nothing here changes the Stage 02 contracts. `production` is "first start" through the same rollout path, because `docker rollout` starts the service when no container exists.

## Modified components

New: `docker-compose.traefik.yml`, `docker-compose.traefik-tls.yml`, `docker-compose.traefik-acme.yml`, `scripts/install-docker-rollout.sh`, `scripts/deploy.sh`, `scripts/rollback.sh`, `scripts/smoke-rollout.sh`, `tests/deploy/{docker-compose.traefik.yml,.env.smoke,Dockerfile.broken}`.
Changed (shared files, kept small): `scripts/compose.sh` (Traefik selection, `--preflight`, `--rollout`, `IMAGE_TAG` fallback and placeholder exemption), `scripts/lib.sh` (`env_value`), `docker-compose.yml` (app health check interval 5 s, timeout 3 s), `Makefile` (a `##@ Production` block before `##@ Quality`; the help column is 20 characters wide so `production-rollback` fits).

## Validation (phase 1, static only)

Run in WSL Debian (`docker compose` v5.1.4, `docker rollout` v0.14).

| Check | Result |
|---|---|
| `compose.sh production --preflight` (runs `config -q`) for Traefik off, http, tls, acme, each with and without `internal-dbs`, `.env.example` with placeholders replaced, `TRAEFIK_NETWORK=bridge` | 8 of 8 rc 0; services `app queue-worker rabbitmq scheduler`, plus `mysql redis` with the profile |
| Same without Traefik: labels and external network | none present |
| Merged labels in acme mode | `enable`, `docker.network`, router `rule`/`entrypoints`/`service`/`tls`/`tls.certresolver`, service `loadbalancer.server.port` |
| Resolver without TLS; `TRAEFIK_ENABLED=yes` | both stop with a clear message |
| `compose.sh staging config -q`, `staging --test config -q` | rc 0 |
| `IMAGE_TAG` placeholder: `.env.example` | stops listing `IMAGE_TAG` and the other placeholders; with `IMAGE_TAG=v1` only the others |
| `install-docker-rollout.sh` twice; `docker rollout --help` | installed, second run no-op, usage printed |
| `flock -n` on the worktree (drvfs) | second lock refused |
| `release_matches` | 12 cases (semver with and without `v`, full/short/`sha-` SHA, `dev`, branch) behave as designed |
| `docker inspect` template `{{.Config.Healthcheck.Interval.Seconds}} ...` on a running container | `10 3 5` |
| Traffic loops, analysis helpers and `missing_uploads` against a local mock server | 269 requests recorded, no bad status; a slow upload took 13 s; a bogus id is reported missing |
| shellcheck (`koalaman/shellcheck:stable`, `-S style`) on `compose.sh lib.sh deploy.sh rollback.sh install-docker-rollout.sh smoke-rollout.sh ensure-app-key.sh` | clean |
| `make help`, `make -n production-deploy|rollback|pull` | targets listed; missing `TAG` stops with exit 2 |

## Phase 2 results (`make smoke-rollout`, WSL Debian, one run, exit 0)

`main` (Stage 03b) was merged without conflicts. The first run passed every check. The only fix was in the test script: the worktree's `.git` file points to a Windows path that WSL's git cannot read, so the snapshot of the tree falls back to `tar` with excludes when `git rev-parse` fails (`0f8d46a`).

Traffic: pages (`/`, `/up`, `/documents`), assets named by the fetched HTML, fast uploads of `sample.pdf` (session cookie + CSRF) and slow uploads (`--limit-rate 60`, about 13 s in flight). Four concurrent loops, no keep-alive reuse between requests.

**Scenario 1: smoke-a to smoke-b** (`deploy.sh` took 115 s; the rollout step started 10 s after the script, the app was replaced about 100 s later; 8 s baseline before and 15 s traffic after)

| Window | Requests |
|---|---|
| before the deploy | 190 |
| during the deploy | 2661 |
| after the deploy | 349 |
| total | 3200, **0 failed**, 0 x 502/503/504/000 |

Status histogram: asset 200 x 746, html 200 x 373, page 200 x 515, `/up` 200 x 515, documents 200 x 515, upload-fast 201 x 257, upload-slow 201 x 11, page requests for the upload sessions 200 x 268. Uploads: 268 of 268 returned 201 (221 inside the deploy window); 10 slow uploads were in flight during the deploy and all returned 201. Slowest requests: upload-fast 3.6 s, upload-slow 13.3 s (the throttled one), asset/documents/up 0.8 s. Traefik's own access log showed no 502/503/504. Both stylesheets were referenced by pages during the test and both returned 200 afterwards; app, scheduler and queue-worker ran smoke-b; the old container was gone; `.deploy/current` was `smoke-b`; all 268 uploaded ids were in the listing.

**Scenario 2: smoke-broken (never healthy)** (`deploy.sh` took 82 s and exited **9**; the 60 s health timeout is the bulk)

| Window | Requests |
|---|---|
| before | 203 |
| during | 1927 |
| after | 260 |
| total | 2390, **0 failed**, 0 x 502/503/504/000 |

Uploads: 200 fast + 8 slow, all 201 (167 inside the window). The smoke-b app container was the same one as before (ID unchanged), no smoke-broken container remained, scheduler and queue-worker were not touched, `.deploy/current` stayed `smoke-b`, the page still named the smoke-b stylesheet, and all 476 uploaded documents (both scenarios) were listed.

Release log of the run: `action=deploy tag=smoke-a ... previous=none`, then `action=deploy tag=smoke-b ... previous=smoke-a`. First deployment (images present, fresh volumes): 29 s from infra start to done, migrations ran once (4 migrations), no seeder. Drain pause was computed as 28 s. The Traefik behaviour (unhealthy or starting containers are not routed) was confirmed on `traefik:v3.8.2` by these results: the new container was never routed while starting, and the drained old one produced no 502/503. `docker logs --since <epoch.fraction>` worked as used (the Traefik 5xx check requires successful requests in the window, which it found). At the end of the run the smoke project, its volumes, the Traefik project, the network and the three images were removed; no other Compose project was touched.

Not exercised by the smoke test: a registry pull (`SKIP_PULL=1`), TLS/ACME routing, `rollback.sh` end to end (it calls the same `deploy.sh --rollback` path), and a deployment with external MySQL/Redis.

## Commits

| Hash | Subject |
|---|---|
| `e308b71` | build(compose): add traefik overrides for http, tls and acme |
| `6a894df` | build(compose): select traefik overrides and expose rollout in compose.sh |
| `9bf6382` | build(deploy): add pinned docker-rollout installer |
| `1e59a60` | build(compose): shorten app health check interval for faster draining |
| `6bc5eaf` | feat(deploy): add zero-downtime production deployment script |
| `b386bab` | feat(deploy): add rollback through immutable image tags |
| `f5480fc` | build(make): add production targets |
| `246779a` | test(deploy): add rollout smoke test under continuous traffic |
| `62e3abf` | build(deploy): mark deployment scripts executable |
| `ac3805a` | docs(stage-07): add stage decisions draft |
| `7761941` | merge of `main` (Stage 03b) |
| `0f8d46a` | fix(deploy): copy the tree for the smoke build when git is unusable |
| next | docs(stage-07): record the smoke test results |

## Known limitations

- Single host, single Compose project; `docker rollout` is not a cluster orchestrator.
- The drain pause does not cover requests longer than 53 s (Caddy's grace period ends them).
- The `scheduler` is recreated, not rolled: a task that is running at that moment is stopped with the container and picked up by the next minute, protected by Redis locks.
- The database is never rolled back (see above).
- Runtime behaviour is verified only by the one smoke run above (Docker Desktop, WSL, one host).

## Orchestrator review

Reviewed `deploy.sh` (non-blocking `flock`, OCI label verification, `--no-recreate` infra, one-off migration container from the new image, `docker rollout` with a drain pre-stop hook whose pause is derived from the healthcheck interval × retries + timeout + margin, background services recreated separately, explicit exit codes, release record), overrides and Makefile targets. Phase 2 smoke results accepted as reported (≈5600 requests across both scenarios, 0 failures, 476/476 uploads 201, failed-readiness deploy exits 9 with the old release serving). Not covered locally (documented limitation): registry pull from GHCR, TLS/ACME routing, `rollback.sh` end to end (shares the `deploy.sh` path), external MySQL/Redis. The commit table row for `af7d1e5` reads "next" (history not rewritten). Merged in `7968745`; `make ci` on merged `main` passes.
