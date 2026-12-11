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

STAGING = bash scripts/compose.sh staging
# Optional service name for logs: make staging-logs SERVICE=queue-worker
SERVICE ?=

.PHONY: help
help: ## Show this help
	@awk 'BEGIN {FS = ":.*## "} /^[a-zA-Z0-9_-]+:.*## / {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

##@ Staging

.PHONY: staging-key
staging-key: ## Create the staging APP_KEY (companion file, never overwritten)
	@bash scripts/ensure-app-key.sh '$(STAGING_ENV_FILE)'

.PHONY: staging-build
staging-build: staging-key ## Build the application image once (all services share it)
	$(STAGING) build

.PHONY: staging
staging: staging-build ## Build, initialise and start staging, wait until healthy
	$(STAGING) up -d --wait --remove-orphans
	@echo
	@bash scripts/staging-urls.sh '$(STAGING_ENV_FILE)'

.PHONY: staging-deploy
staging-deploy: staging-build ## Rebuild and recreate every staging container (data volumes stay)
	$(STAGING) up -d --wait --remove-orphans --force-recreate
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
.PHONY: test
test: export SKIP_BUILD = 1
test: test-image test-unit test-integration ## All automated tests available so far

.PHONY: lint
lint: ## Code style check (pint --test)
	bash scripts/run-tests.sh lint

.PHONY: analyse
analyse: ## Static analysis (phpstan)
	bash scripts/run-tests.sh analyse

.PHONY: ci
ci: export SKIP_BUILD = 1
ci: test-image lint analyse test-unit test-integration ## Local CI: lint, analyse, unit, integration
