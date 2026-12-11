**English** | [Русский](PROMPTS_AND_REASONING.ru.md)

# Prompts and decisions behind the AI-assisted development

I built this project with AI agents. This file collects what that took: the prompts I used to set the work, how I split it between models, and why the project is built the way it is. The technical details of each stage live in `STAGE_##_DECISIONS.md`; progress and the contracts between stages are in [`IMPLEMENTATION_PLAN.md`](IMPLEMENTATION_PLAN.md).

## 1. Source material

| File | What it is |
|---|---|
| [`MAIN_PROMPT.md`](MAIN_PROMPT.md) | The main prompt. It turns the assignment into a production-ready service: Octane + FrankenPHP, Docker, Traefik, zero-downtime deployment, tests, CI, documentation. It is the primary source of requirements and acceptance criteria. |
| [`IMPLEMENTATION_PLAN.md`](IMPLEMENTATION_PLAN.md) | The stage-by-stage plan written by the orchestrator: dependencies, acceptance criteria and contracts (database schema, event format, HTTP API, `data-testid` selectors, environment variables). |

## 2. Orchestration prompt

I started the work with this prompt. It defines the roles and the process rules; the product requirements come from `MAIN_PROMPT.md`:

```text
Act as the lead technical architect, orchestrator, and independent code reviewer for this project.

Read `decisions/MAIN_PROMPT.md` in full and treat it as the primary source of requirements and acceptance criteria.

Follow this workflow:

1. Initialize a Git repository in the current directory if one does not already exist. Inspect the initial files, configure `.gitignore`, and create an initial commit before starting implementation. Preserve existing Git history if present.
2. Analyze the requirements and existing repository. Create a stage-by-stage implementation plan in `decisions/IMPLEMENTATION_PLAN.md`, defining dependencies, deliverables, and acceptance criteria for each stage.
3. Delegate implementation tasks to subagents running the **Sonnet** model. Provide each subagent with relevant requirements, architectural decisions, context from previous stages, and clearly defined acceptance criteria.
4. Parallelize independent tasks where possible, while respecting dependencies and preventing conflicting file modifications. Use isolated Git worktrees or branches when concurrent changes may conflict.
5. Require every subagent to commit its completed work using meaningful, atomic commits following the Conventional Commits specification. Do not allow unrelated changes, generated artifacts, credentials, or temporary files to be committed.
6. After each stage, act as an independent code reviewer. Inspect the implementation and Git diff for bugs, security vulnerabilities, architectural issues, regressions, and discrepancies with the original requirements. Execute relevant tests and validation commands.
7. Delegate identified issues back to Sonnet subagents for correction. Require separate commits for review fixes. Repeat the review and correction cycle until all stage acceptance criteria are satisfied.
8. Document each stage in `decisions/STAGE_##_DECISIONS.md` (zero-padded stage number), including:
   - Implemented functionality.
   - Architectural and technical decisions with rationale.
   - Modified components.
   - Review findings and applied corrections.
   - Test and validation results.
   - Relevant Git commit hashes.
   - Known limitations and unresolved issues.
9. Update `decisions/IMPLEMENTATION_PLAN.md` with the current progress and commit the stage documentation. Integrate reviewed changes into the main working branch. Do not proceed to dependent stages until the preceding stage has passed review and all its changes have been committed.
10. After completing all stages, perform a comprehensive final review against `decisions/MAIN_PROMPT.md`, execute the full available test suite, and document the results in `decisions/FINAL_REVIEW.md`. Commit the final documentation and verify that the Git working tree is clean.

Your primary responsibility is orchestration, architectural consistency, quality control, requirement compliance, and Git history integrity. Delegate implementation work to Sonnet subagents rather than implementing everything yourself.
Do not squash or rewrite existing commit history. Do not push changes to a remote repository unless explicitly requested.
Do not stop after planning or require confirmation between stages. Continue autonomously until all requirements are implemented, reviewed, validated, and committed. Never claim successful validation without actual execution.
```

## 3. Models and roles

| Role | Model | What it does |
|---|---|---|
| Orchestrator, architect, reviewer | Claude Opus 5.5 | Writes the plan and contracts, briefs the agents, reviews every stage, re-runs the checks itself, merges branches, keeps the decision records. Writes almost no code itself. |
| Stage implementers | Claude Sonnet 5.5 (subagents) | Implement stages and review fixes, run the checks, make atomic commits and draft `STAGE_##_DECISIONS.md`. |
| Advisor | Claude Fable 5.2 (advisor) | Sees the orchestrator's whole history and gives short recommendations at key points: before the architecture is fixed and before the work is declared done. |

Why this split. There is a lot of code, and writing all of it with the most expensive model makes no sense, so implementation went to Sonnet. Mistakes cost the most at the architecture and review level. That is where Opus works: it keeps the contracts between stages consistent and checks the agents' results with its own runs instead of trusting their reports. Fable 5.2 is attached as an advisor. It brings a more senior model's view where it matters most without spending its tokens on generating code. The advisor reads the context that already exists and answers briefly, so a consultation costs far less than having the senior model run the whole job.

The orchestrator held the first consultation before writing the plan. The advice turned straight into concrete actions:

- **Check PHP 8.6 before planning.** A trial build of the extensions showed that phpredis does not compile on PHP 8.6. The project uses Predis.
- **Check the `laravel-queue-rabbitmq` source for publisher confirms.** They are not there. A custom queue class implements publish confirmation.
- **Sort image tags by version, not by update date.** This changed the chosen Redis and RabbitMQ versions.
- **Protect the Git history technically, not just with a line in the brief.** A local `commit-msg` hook now accepts only Conventional Commits and rejects attribution trailers such as `Co-Authored-By`.
- **Fix the contracts before parallel work.** The plan got the database schema, event format, HTTP API, `data-testid` selectors, variable names and ports.
- **Run no more than one or two Docker stacks at a time.** The machine has 8 GB of RAM.
- **Re-run the tests yourself after every stage.** An agent's report does not prove that a check passed.

## 4. How the work went

Every stage went through the same cycle:

1. The orchestrator writes the agent's brief: required reading, file ownership boundaries, acceptance criteria, commit rules.
2. The agent implements the stage, runs the checks in containers and commits.
3. The orchestrator reads the diff and the key files and re-runs the checks itself: `make ci`, bringing staging up, HTTP requests.
4. Problems found go back to a Sonnet agent for a fix, in a separate commit.
5. The review outcome is appended to `STAGE_##_DECISIONS.md`, and the plan status is updated.

Independent stages ran in parallel in separate git worktrees. When two agents needed Docker at the same time, each worked in its own Compose project with its own ports and image tags (`STAGING_PROJECT`, `IMAGE_TAG`, `TEST_IMAGE`). After review the orchestrator merged the branches into `main`.

Examples of what review found:

- the MySQL root password reached the application containers through the shared env file (fixed: MySQL generates a random root password, the variable was removed);
- cleanup of expired files handled only one batch per minute, so a large stream of expirations built up a backlog (fixed: batches are processed within a time budget);
- `laravel-queue-rabbitmq` 15.0.2 crashes on the first message under Laravel 13.46 because the `Worker` signature changed. The orchestrator confirmed this in the source and accepted an adapted copy of the consumer loop, together with the condition for removing it.

## 5. My instructions during the work

I adjusted the course several times while the work was running. The orchestrator recorded each instruction in the plan and passed it on to the agents.

| Instruction | What changed |
|---|---|
| Drop Nginx, since FrankenPHP already works with Caddy | Nginx was removed from `MAIN_PROMPT.md` and the plan. FrankenPHP (Caddy) is now the only HTTP server and serves static files itself, Traefik routes straight to `app`, one image is published. So that the old and new `app` can serve each other's assets during a rollout, hashed files live in a shared volume that keeps the last N releases. |
| Run some stages in parallel to go faster | The UI, affected E2E spec selection and GHCR cleanup ran in parallel with the backend in separate worktrees. |
| Check Docker bind mounts and unit-test parallelism | A separate stage 03b. Sources are baked into the image without bind mounts, dependencies sit in their own layer, the test image is built once per `make ci`, integration tests run through paratest with a separate MySQL database per process. A warm `make ci` went from 72 to 42–47 seconds. |
| Move stage 7 ahead of E2E, and the documentation too | Deployment and the documentation draft went before E2E and CI. The deployment smoke test waited for Docker to free up. |
| Write the documentation with the `human-writing` skill in Russian first, then translate it into English | `README.ru.md` is written first and is the primary version; `README.md` is its translation. This file was made the same way. |
| Ask the test-optimization agent to write a parallel-testing guideline for other AI agents | [`AGENTS.md`](../AGENTS.md) was added: how to run tests, separate databases per worker, `ParallelTesting::token()` suffixes, no fixed `sleep`. `CLAUDE.md` points to it. |
| Stage 03b is taking too many measurements, hurry it up | Benchmarking stopped; the report used the numbers already collected. |
| Ship the first version without E2E, with only CI and a test scaffold | The first version ships with CI and the E2E scaffold (Playwright config, runner image, helpers, make targets). The specs themselves moved to the last stage. |

## 6. Key technical decisions

- **PHP 8.6 and Predis.** The assignment asks for the latest stable PHP 8.x. The phpredis extension does not build on 8.6, while Predis is pure PHP and supported by Laravel.
- **Transactional outbox.** Deleting a document and writing the event to the outbox happen in one MySQL transaction; the physical file is removed after the commit. A transaction cannot roll back the filesystem or RabbitMQ, so the consistency boundary is drawn explicitly. If RabbitMQ is down, the event waits in the table and is published later.
- **Exactly one event per document.** Deletion starts with a conditional `UPDATE ... WHERE deleted_at IS NULL`, and one call wins. A unique key in the outbox guards against duplicates. Manual and automatic deletion go through the same service.
- **At-least-once delivery.** The relay publishes with publisher confirms, and the consumer drops repeats by `event_id`. If the process dies between sending the email and recording it, the email may arrive twice. This limitation is documented.
- **Logical and physical expiry.** An expired file disappears from the application immediately based on `expires_at`, and the scheduler removes it physically once a minute.
- **Content checks, not file names.** PDF and DOCX are detected by signatures and `finfo`. DOCX is inspected without unpacking it to disk, with limits on the number of entries, total size and compression ratio; macros are rejected.
- **Zero-downtime deployment.** `docker rollout` starts a new container. Before the old one stops, a pre-stop hook creates `/tmp/drain`, the health check turns unhealthy, and Traefik stops sending traffic there. The smoke test under continuous load passed about 5600 requests without a single error. It also confirmed that with an image that never passes its health check the deployment exits with an error and the old version keeps serving.
- **Affected E2E spec selection.** A path-to-spec map plus a fallback to the full suite: changes to infrastructure, lockfiles or unknown paths run every spec. Relying on `--only-changed` alone is not enough, because Playwright does not see PHP changes.
- **GHCR cleanup.** Existing actions cannot keep semver tags and the N latest versions while protecting child manifests and attestations, so the project has its own planner with dry-run by default.

## 7. Git discipline

- All commits follow Conventional Commits. A local hook rejects other messages and any AI attribution trailers.
- History is never rewritten. When a commit message was inaccurate, the stage record says so and the commit stays as it is.
- Worktree branches are merged into `main` with `--no-ff`, and only after review.
- `.env` files, keys, `vendor/`, `node_modules/` and build output never enter the repository.

## 8. What is not verified

Only what could not be checked in the local environment:

- GitHub Actions have not run on GitHub because the repository has no remote. The workflows were checked with `actionlint`, and the make targets they call were run locally.
- TLS/ACME routing through a real Traefik, pulling from the real GHCR, a full `rollback.sh` run and external MySQL/Redis were not tested.
- The Playwright E2E specs are deferred to the last stage, as I decided.

The verdict on the first version will be in [`FINAL_REVIEW.md`](FINAL_REVIEW.md).
