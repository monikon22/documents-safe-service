# Stage 08b: CI skip for documentation, and the Stage 08 health check fix

Two pieces of work after the first GitHub run (run 48836492350). The first one is a review fix of Stage 08, the second one is the owner requirement that documentation changes must not start the pipeline. README files were not touched: the documentation sync stage (09f) will add the convention there.

## Part 1. Review fix of Stage 08: `make staging` failed on the runner

### Symptom

Job "Staging stack and E2E", step `make staging` (`compose up -d --wait --remove-orphans --no-build`). Every container was up (`app` healthy, `scheduler` and `queue-worker` "Up"), yet the step failed:

```
container documents-safe-staging-queue-worker-1 has no healthcheck configured
make: *** [Makefile:54: staging] Error 1
```

### Root cause

The `base` stage of the Dockerfile sets `HEALTHCHECK NONE`: the probe of the FrankenPHP base image asks Caddy's admin API and is wrong for a scheduler or a worker. `app` has its own check in `docker-compose.yml`; `scheduler` and `queue-worker` had none.

`up --wait` waits for every service. What it does with a container that has no health check depends on the Compose version:

| Compose | Container with `HEALTHCHECK NONE` and no check in the Compose file |
|---|---|
| 5.1.x (local, v5.1.4) | falls back to "running" (`Test[0] == "NONE"` counts as no check) |
| 2.38.2 (GitHub `ubuntu-24.04`) | `container.Config.Healthcheck == nil` is the only fallback; the image's `NONE` check is not nil, so the code reaches `State.Health == nil` and returns `container <name> has no healthcheck configured` |

Both facts are from `pkg/compose` of docker/compose (`isServiceHealthy`, tags v2.38.2 and main). The image-level `NONE` only became harmless in a newer Compose, so the same stack passed locally and failed in CI.

**Runner Compose version.** The `actions/runner-images` readme `images/ubuntu/Ubuntu2404-Readme.md` (image version 20261129.29.1, read 2026-12-11) lists `Docker Compose 2.38.2`. The runner image moves on, so the fix must not depend on this number.

### `--wait` semantics, checked in the source

- Every service of the project is checked once the plan has run. The condition is `service_completed_successfully` for a service that another service lists under `depends_on` with that condition, otherwise `running_or_healthy`.
- `init` is such a service (`app`, `scheduler` and `queue-worker` wait for it with `service_completed_successfully`). A one-shot that has exited with code 0 is therefore accepted on both versions. A non-zero exit fails `up`. `init` needs no health check and must not get one (an exited container never turns healthy). Locally the log shows `init Exited` and `up` succeeds; the 2.38.2 source path is the `isServiceCompleted` branch, which does not look at health at all.
- For every other service: Compose 2.38.2 needs a Compose-visible health check and waits for `healthy`; `unhealthy` fails the command immediately; `starting` keeps waiting.
- So a health check on `scheduler` and `queue-worker` is correct for old and new Compose, and a failing check after `start_period` makes `make staging` fail, which is what `--wait` is for.

### The fix (`docker-compose.yml`)

Cheap process-alive checks, no `procps`, no new code in the application:

```yaml
scheduler:
  healthcheck:
    test: ["CMD-SHELL", "grep -qaP '^php\\x00artisan\\x00schedule:wor[k]\\x00' /proc/[0-9]*/cmdline"]
    interval: 5s
    timeout: 3s
    retries: 3
    start_period: 20s
queue-worker:
  healthcheck:
    test: ["CMD-SHELL", "grep -qaP '^php\\x00artisan\\x00rabbitmq:consum[e]\\x00' /proc/[0-9]*/cmdline"]
    interval: 5s
    timeout: 3s
    retries: 3
    start_period: 30s
```

How it works:

- `/proc/<pid>/cmdline` holds the arguments separated by NUL bytes. `grep -P` reads the NULs (`\x00`) and the pattern is anchored at the start of the file, so only a process whose argv starts with `php artisan schedule:work` (or `rabbitmq:consume`) counts.
- The anchor matters for the worker. Its container starts as `sh -c "php artisan messaging:setup && exec php artisan rabbitmq:consume ..."`, and PID 1 (`docker-init ... sh -c ...`) carries the same words. Only the `php` process left after `exec` matches, so the worker is not healthy while `messaging:setup` runs or when the consumer is gone but a wrapper remains.
- The bracket (`wor[k]`, `consum[e]`) keeps the probe's own `sh -c` command line from matching itself: the text `wor[k]` does not match the regular expression `wor[k]`. Checked: the worker pattern run in the scheduler container exits 1, the scheduler pattern exits 0.
- A probe takes about 50 ms (`grep` over about ten small files). Interval 5 s is the same as `app`. Docker does the first probe one interval after the start, so the service turns healthy about 5 s after it starts, in parallel with `app`. `start_period` only stops early failures from counting (the worker runs `messaging:setup` first).

I did not use a heartbeat file written by the worker loop. It would need application code in two long-running Laravel commands (and a writable path), and the real signal it gives (a stuck loop) is not something this stage needs; the owner asked for `make staging` not to get slower. See "Known limitations".

### What happens when the process goes away

Measured on the `documents-safe-s09` stack:

| Test | Result |
|---|---|
| `make staging`, fresh volumes | exit 0 after 1 min 32 s including the cold MySQL initialisation; scheduler, queue-worker and app all turned `Healthy` in the same step; `init` `Exited` (0) |
| `docker inspect` health | scheduler `healthy`, queue-worker `healthy`, restarts 0 |
| `kill -9` of the consumer process inside `queue-worker` | the container exits (PID 1 follows its child), the restart policy (`unless-stopped`) starts it again: `RestartCount` 1, health `starting` after 3 s, `healthy` after 6 s |
| `kill -9` of `schedule:work` in `scheduler` | same: restart, `healthy` after about 6 s |
| a container of the same image with the scheduler probe and `sleep 600` (no scheduler process, interval 1 s, retries 2) | `running`, health `unhealthy`, failing streak 5 |
| `make ci` (same isolation variables) | exit 0 in 3 min 8 s: Pint 109 files, PHPStan no errors, unit, 130 integration tests (721 assertions), then `make staging` again (a recreate of the changed services, all `Healthy`) and `make test-e2e-affected`: the changed `docker-compose.yml` and workflow select the full suite, which has 0 specs |
| `make staging-destroy` | stack and volumes of `documents-safe-s09` removed; the default `documents-safe-staging` project was not touched |

So in the normal failure (the process dies) the container restarts and the health check only has to confirm that the replacement is up. `unhealthy` is reported when the process is missing while the container lives, and `up --wait` then fails with a clear message.

### `scripts/deploy.sh` (Stage 07)

Not changed. Step 9 recreates the two services with `up -d --no-deps --force-recreate` (no `--wait`). Step 10 (`verify_once`) already accepts `-` or `healthy` for health and requires `running`; it polls every 3 s until two consecutive passes, with `READY_TIMEOUT` 120 s, so a `starting` state only delays the verification by a few seconds. Checked on the s09 stack with the same command as step 9: both services were `healthy` about 7 s after the new containers started (the 26 s before that is the stop of the old containers, `stop_grace_period`). Nothing in `smoke-rollout.sh` or `rollback.sh` reads the health of these two services.

### Not verified

- The Compose 2.38.2 binary was not executed (downloading and running it was not allowed in this session). Its behaviour is read from the source at the v2.38.2 tag. The next GitHub run is the real check; the "Watch on the first run" item of `STAGE_08_DECISIONS.md` about `up --wait` and `init` is answered by the source reading above.

## Part 2. Stage 08b: skip the pipeline for documentation

Owner requirement (2026-12-11): a documentation change must not run the pipeline.

### `paths-ignore` (`.github/workflows/ci.yml`)

`push` and `pull_request` got the same list:

```
README*.md   decisions/**   docs/**   AGENTS.md   CLAUDE.md
```

- The workflow starts when at least one changed file is outside the list. A change of `README.md` plus one line of code runs the pipeline. A push of several commits is judged by all files changed by the push.
- `schedule` and `workflow_dispatch` have no path filters and are not affected.
- **Tags.** GitHub docs ("Workflow syntax", `on.<push>.paths`): "Path filters are not evaluated for pushes of tags." A `v*` tag push therefore still runs, even if the tagged commit only changed documentation. No restructuring was needed. A tag push cannot be tried before a release exists, so this stays a docs-based guarantee until the first `v*` tag.
- `branches: [main]` and `paths-ignore` in the same `push` filter: both must match for a branch push (GitHub docs), the usual case.
- The list is written out twice, not shared through a YAML anchor: five lines are not worth depending on alias support in every tool that reads workflow files.
- `.github/**`, `Makefile`, scripts, `composer.*` and so on stay outside the list: they change what CI does.

### `[skip ci]` in the commit message

GitHub docs ("Skipping workflow runs"): a `push` or `pull_request` run is skipped when the commit message contains `[skip ci]`, `[ci skip]`, `[no ci]`, `[skip actions]` or `[actions skip]` (also the trailer `skip-checks: true`). For a pull request the HEAD commit counts. For a push the docs only say that the instruction applies to the run triggered by the commit that contains it; the stage brief says the head commit of a multi-commit push is the one that counts (not spelled out in the docs), so do not rely on a marker in an earlier commit. It does not stop `pull_request_target`, `schedule` or `workflow_dispatch` (none of them is used on a commit message).

Convention (in `AGENTS.md`, section "CI and commit messages"): a Conventional Commits subject, ` [skip ci]` at the end for a change that needs no pipeline (`docs(readme): fix typo [skip ci]`), never for code. Path filters already cover the documentation paths, so the marker is for changes the filters do not know (a comment in a script, an `.editorconfig` tweak).

The local `commit-msg` hook (`.git/hooks/commit-msg`, untracked) needs no change. Its subject pattern has no end anchor, so the suffix passes:

```
printf 'docs(readme): fix typo [skip ci]\n' > m && sh .git/hooks/commit-msg m    # exit 0
printf 'fix: x\n\nCo-Authored-By: a\n' > m && sh .git/hooks/commit-msg m          # exit 1 (rejected, as before)
```

### Consequences to know

**Required status checks.** When a workflow is skipped by a path filter, a branch filter or a commit message, its checks stay "Pending" (GitHub docs). If branch protection or a ruleset on `main` requires the `CI` jobs, a documentation-only pull request can never be merged: the required checks never report. Ways out, when protection is switched on:

1. Do not require the CI jobs for documentation (no rule, owner merges with a bypass), or merge documentation straight to `main` by direct push.
2. Add a small always-running workflow with the same job names that passes for documentation-only changes (the GitHub-documented workaround), or one required "gate" job that runs on every event and reports success when the pipeline was skipped. Not built: no branch protection exists yet, and a fake green check is not something to add before it is needed.
3. For a single pull request that carries `[skip ci]` in the HEAD commit, push one more commit without the marker (GitHub's own advice).

**Images.** A skipped push builds nothing and publishes nothing, so there is no `sha-<commit>` image for a documentation-only commit on `main`. `latest` and `main` keep pointing at the last published code. Deploy a release tag or the SHA of the last commit that went through CI (written in `AGENTS.md`). `scripts/deploy.sh` stops with exit code 5 (pull failed) for a SHA without an image.

**Nightly.** The scheduled run is independent of skips and keeps checking `main` every night, so a documentation commit marked `[skip ci]` by mistake on top of broken code is found the next night.

### Validation

```
MSYS_NO_PATHCONV=1 docker run --rm -v "D:/Projects/Intellij Idea/documents-safe-service:/repo" -w /repo rhysd/actionlint:1.7.12 -color
# exit 0
```

The skip itself needs GitHub: the first documentation-only push after this stage shows "no run" in the Actions tab, and the push that carries the workflow change (it touches `.github/**`) still runs.

## Commits

- `fix(compose): give scheduler and queue-worker meaningful health checks` (`docker-compose.yml`)
- `ci: skip the pipeline for documentation-only changes` (`.github/workflows/ci.yml`)
- `docs(agents): document the skip-ci convention` (`AGENTS.md`)
- `docs(stage-08b): ...` (this file)

## Known limitations

- The health checks say that the process exists, not that it makes progress. A scheduler that is alive but does not tick, or a consumer that hangs inside a job, stay `healthy` (`--timeout=60` of the consumer and the hourly `--max-time` limit the second case). A heartbeat written by the loop would cover it and can be added when it is needed.
- Docker does not restart a container for `unhealthy`; the restart policy acts on exit only. The status exists for `up --wait`, `docker ps` and `scripts/deploy.sh`.
- The pipeline never ran with these changes on GitHub. See "Not verified".

## Orchestrator review and GitHub results

Reviewed `060ffac`, `c90520b`, `7d9c726`, `dae7396`: process-alive health checks scanning `/proc/*/cmdline` (no procps, bracket pattern excludes the probe itself, anchored so the `sh -c` wrapper does not match); `paths-ignore` only on `push`/`pull_request`. The GitHub docs (Skipping workflow runs) state that the skip strings apply to "the commit message in a push, or the HEAD commit of a pull request" and that skipped checks stay "Pending" and block a PR when required — the convention in `AGENTS.md` is to put `[skip ci]` in the last commit of a push.

GitHub Actions results (repository `monikon22/documents-safe-service`):
- Run 48836492350 (`a6fcfa0`): quality, unit, integration, assets, build — success; staging-e2e — failure at `make staging` (`container documents-safe-staging-queue-worker-1 has no healthcheck configured`, Compose 2.38.2 on the runner); publish skipped. Root cause fixed in `060ffac`.
- Run 48840754920 (`dae7396`): all jobs success, including staging-e2e and publish; security skipped (push event, by design).
- Verified by the orchestrator: `ghcr.io/monikon22/documents-safe-service-app:latest` is pullable anonymously; labels `org.opencontainers.image.revision=dae7396ed5aaae4d2614afd92f48022a5d76b073`, `org.opencontainers.image.version=sha-dae7396ed5aaae4d2614afd92f48022a5d76b073`. Listing package versions needs a token with `read:packages` (not available locally).
