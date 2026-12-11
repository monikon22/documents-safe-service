# syntax=docker/dockerfile:1
#
# Playwright runner: browsers, node_modules and the E2E sources baked in, no
# bind mount. Built from the repository root (docker-compose.test.yml, service
# e2e); tests/e2e/Dockerfile.dockerignore limits the context to what is copied
# below. The base image tag must match @playwright/test in package.json.
#
#   docker build -f tests/e2e/Dockerfile -t documents-safe-e2e:local .

FROM mcr.microsoft.com/playwright:v1.66.0-noble

WORKDIR /e2e

# Dependency layer: changes with the lock file only.
COPY package.json package-lock.json .npmrc ./
RUN --mount=type=cache,target=/root/.npm \
    npm ci --no-audit --no-fund

# Sources: a spec change rebuilds only these layers.
COPY playwright.config.ts ./
COPY scripts/e2e-affected.mjs ./scripts/e2e-affected.mjs
COPY tests/e2e ./tests/e2e
COPY tests/Fixtures/files ./tests/Fixtures/files

CMD ["npx", "playwright", "test"]
