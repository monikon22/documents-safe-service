#!/usr/bin/env bash
# Dependency security audits against the lock files: `composer audit` and
# `npm audit`. The lock files are streamed into throw-away containers (no bind
# mount, nothing is installed). Needs network access to the advisory databases.
#
#   scripts/audit.sh
#
# Exit codes: 0 no known vulnerabilities in either, 1 vulnerabilities found or an audit failed.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

# Same pins as the Dockerfile.
composer_image="$(sed -n 's/^ARG COMPOSER_IMAGE=//p' Dockerfile)"
node_image="$(sed -n 's/^ARG NODE_IMAGE=//p' Dockerfile)"
[[ -n "$composer_image" && -n "$node_image" ]] || { echo "audit: cannot read the image pins from the Dockerfile" >&2; exit 1; }

status=0

echo "== composer audit ($composer_image)"
tar -cf - composer.json composer.lock \
    | docker run --rm -i "$composer_image" sh -c 'mkdir /w && tar -xf - -C /w && cd /w && composer audit --locked --no-interaction' \
    || status=1

echo "== npm audit --omit=dev ($node_image)"
tar -cf - package.json package-lock.json .npmrc \
    | docker run --rm -i "$node_image" sh -c 'mkdir /w && tar -xf - -C /w && cd /w && npm audit --omit=dev' \
    || status=1

exit "$status"
