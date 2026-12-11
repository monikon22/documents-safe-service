# Documents Safe - entry point for staging and test workflows.
# Complex logic lives in scripts/*.sh; this file only wires targets to them.
# Needs GNU make, bash and Docker Compose v2. Run `make help`.

SHELL := bash
.SHELLFLAGS := -eu -o pipefail -c
.DEFAULT_GOAL := help

# Overridable, e.g. `make staging STAGING_ENV_FILE=.env.ci IMAGE_TAG=abc123`.
STAGING_ENV_FILE ?= .env.staging
PROD_ENV_FILE    ?= .env
STAGING_PROJECT  ?= documents-safe-staging
PROD_PROJECT     ?= documents-safe
# Left unset unless given: the value in the env file applies otherwise.
ifneq ($(origin IMAGE_TAG),undefined)
export IMAGE_TAG
endif
# Image name of the test runner (dev target); the default lives in
# docker-compose.test.yml. A parallel checkout sets its own, e.g.
# `make ci TEST_IMAGE=documents-safe-dev:my-branch`.
ifneq ($(origin TEST_IMAGE),undefined)
export TEST_IMAGE
endif
export STAGING_ENV_FILE PROD_ENV_FILE STAGING_PROJECT PROD_PROJECT

# STAGING_NO_BUILD=1 starts the stack from an image that already exists under
# ${APP_IMAGE}:${IMAGE_TAG} (CI loads the image it built once) and never
# builds. `up --no-build` fails when the image is missing.
STAGING_UP_FLAGS := $(if $(filter 1,$(STAGING_NO_BUILD)),--no-build)
# E2E_SCOPE=full makes `make ci` run the whole E2E suite instead of the affected specs.
E2E_SCOPE ?= affected

STAGING = bash scripts/compose.sh staging
PRODUCTION = bash scripts/compose.sh production
# Optional service name for logs: make staging-logs SERVICE=queue-worker
SERVICE ?=

.PHONY: help
help: ## Show this help
	@awk 'BEGIN {FS = ":.*## "} /^[a-zA-Z0-9_-]+:.*## / {printf "  \033[36m%-20s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

##@ Staging

.PHONY: staging-key
staging-key: ## Create the staging APP_KEY (companion file, never overwritten)
	@bash scripts/ensure-app-key.sh '$(STAGING_ENV_FILE)'

.PHONY: staging-build
staging-build: staging-key ## Build the application image once (all services share it)
	@if [ '$(STAGING_NO_BUILD)' = 1 ]; then echo "staging-build: skipped (STAGING_NO_BUILD=1)"; else $(STAGING) build; fi

.PHONY: staging
staging: staging-build ## Build, initialise and start staging, wait until healthy
	$(STAGING) up -d --wait --remove-orphans $(STAGING_UP_FLAGS)
	@echo
	@bash scripts/staging-urls.sh '$(STAGING_ENV_FILE)'

.PHONY: staging-deploy
staging-deploy: staging-build ## Rebuild and recreate every staging container (data volumes stay)
	$(STAGING) up -d --wait --remove-orphans --force-recreate $(STAGING_UP_FLAGS)
	@echo
	@bash scripts/staging-urls.sh '$(STAGING_ENV_FILE)'

.PHONY: staging-stop
staging-stop: ## Stop and remove staging containers (volumes are kept)
	$(STAGING) down --remove-orphans

.PHONY: staging-destroy
staging-destroy: ## Remove staging containers AND volumes (database, files)
	$(STAGING) down --remove-orphans --volumes

.PHONY: staging-logs
staging-logs: ## Follow staging logs (SERVICE=app for one service)
	$(STAGING) logs --follow --tail=100 $(SERVICE)

.PHONY: staging-status
staging-status: ## Show staging services and their health
	$(STAGING) ps --all

.PHONY: staging-migrate
staging-migrate: staging-key ## Run database migrations in staging
	$(STAGING) run --rm -T init php artisan migrate --force

.PHONY: staging-seed
staging-seed: staging-key ## Run the (idempotent) staging seeder
	$(STAGING) run --rm -T init php artisan db:seed --class=StagingSeeder --force

.PHONY: staging-verify
staging-verify: ## Check migrations, seed rows and readiness of the running staging stack
	bash scripts/verify-staging.sh

.PHONY: staging-collect-logs
staging-collect-logs: ## Write the staging logs to LOG_DIR (default staging-logs) with secrets redacted
	bash scripts/collect-staging-logs.sh '$(or $(LOG_DIR),staging-logs)'

##@ Production

.PHONY: install-rollout
install-rollout: ## Install the pinned docker-rollout plugin (checksum verified)
	bash scripts/install-docker-rollout.sh

.PHONY: production-key
production-key: ## Fill an empty APP_KEY in the production env file (never overwritten)
	@bash scripts/ensure-app-key.sh '$(PROD_ENV_FILE)'

.PHONY: production
production: production-key ## First start: validate, pull, start infra, migrate, start the stack
	bash scripts/deploy.sh

.PHONY: production-deploy
production-deploy: ## Zero-downtime release (TAG=<release tag or commit SHA>)
	@test -n '$(or $(TAG),$(IMAGE_TAG))' || { echo "production-deploy: TAG=<release tag> is required" >&2; exit 2; }
	bash scripts/deploy.sh '$(or $(TAG),$(IMAGE_TAG))'

.PHONY: production-rollback
production-rollback: ## Roll back to a published release (TAG=<tag>); the database is not rolled back
	@test -n '$(TAG)' || { echo "production-rollback: TAG=<release tag or commit SHA> is required" >&2; exit 2; }
	bash scripts/rollback.sh '$(TAG)'

.PHONY: production-pull
production-pull: ## Pull the application image (TAG=<tag>, default: the deployed release)
	$(if $(TAG),IMAGE_TAG='$(TAG)' )$(PRODUCTION) pull app

.PHONY: production-stop
production-stop: ## Stop and remove production containers (volumes are kept)
	$(PRODUCTION) down --remove-orphans

.PHONY: production-logs
production-logs: ## Follow production logs (SERVICE=app for one service)
	$(PRODUCTION) logs --follow --tail=100 $(SERVICE)

.PHONY: production-status
production-status: ## Show production services and their health
	$(PRODUCTION) ps --all

.PHONY: production-migrate
production-migrate: ## Run database migrations in production (never seeders)
	$(PRODUCTION) run --rm -T -e ASSET_SYNC=false app php artisan migrate --force

.PHONY: smoke-rollout
smoke-rollout: ## Rollout under continuous traffic with a local Traefik (needs Docker, ~10 min)
	bash scripts/smoke-rollout.sh

##@ Quality

.PHONY: test-image
test-image: ## Build the test image (done once by test and ci)
	bash scripts/run-tests.sh build

.PHONY: test-unit
test-unit: ## Unit tests (in the tests container)
	bash scripts/run-tests.sh unit

.PHONY: test-integration
test-integration: ## Feature and integration tests against MySQL documents_test
	bash scripts/run-tests.sh integration

# The aggregates build the image first and tell the steps to reuse it
# (target-specific variables reach the prerequisites; `build` ignores it).
# Run them without -j: the image has to exist before the steps start.
.PHONY: test-e2e
test-e2e: staging ## Playwright, full suite on staging (E2E_PROJECTS=chromium,firefox,webkit,mobile-chromium)
	bash scripts/run-e2e.sh full

.PHONY: test-e2e-affected
test-e2e-affected: staging ## Playwright, only the specs affected by the Git changes (E2E_BASE_REF, E2E_HEAD_REF)
	bash scripts/run-e2e.sh affected

.PHONY: test
test: export SKIP_BUILD = 1
test: test-image test-unit test-integration test-e2e ## Everything: unit, integration and the full E2E suite

.PHONY: lint
lint: ## Code style check (pint --test)
	bash scripts/run-tests.sh lint

.PHONY: analyse
analyse: ## Static analysis (phpstan)
	bash scripts/run-tests.sh analyse

.PHONY: audit
audit: ## Dependency audits: composer audit and npm audit (needs network, no bind mounts)
	bash scripts/audit.sh

# Local mirror of the push/pull_request pipeline (.github/workflows/ci.yml):
# lint, analyse, unit, integration and the affected E2E specs, the same
# selection a push gets. E2E_SCOPE=full runs the whole suite as the nightly
# run does (nightly also covers firefox and webkit: E2E_PROJECTS=...).
.PHONY: ci
ci: export SKIP_BUILD = 1
ci: test-image lint analyse test-unit test-integration $(if $(filter full,$(E2E_SCOPE)),test-e2e,test-e2e-affected) ## Local CI: lint, analyse, unit, integration, affected E2E (E2E_SCOPE=full for all)
