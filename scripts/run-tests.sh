#!/usr/bin/env bash
# Runs a check inside the `tests` container (image target "dev", no bind
# mount) of the staging stack.
#
#   scripts/run-tests.sh build|unit|integration|lint|analyse
#
# build        Builds the test image (the tests service, target "dev").
#              Every other kind builds it first, unless SKIP_BUILD=1: the
#              aggregate Makefile targets (test, ci) build once and set it.
# unit         Unit suite, no services needed.
# integration  Feature and Integration suites against the MySQL database
#              documents_test, Redis database 15 and RabbitMQ of the stack.
# lint         pint --test
# analyse      phpstan
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

kind="${1:-}"
env_file="${STAGING_ENV_FILE:-.env.staging}"
compose=(bash scripts/compose.sh staging --test)

# phpunit boots the framework, which needs an application key.
bash scripts/ensure-app-key.sh "$env_file" >/dev/null

run_args=(run --rm -T)
case "$kind" in
    unit)
        run_args+=(--no-deps)
        command=(php artisan test --testsuite=Unit)
        ;;
    lint)
        run_args+=(--no-deps)
        command=(vendor/bin/pint --test)
        ;;
    analyse)
        run_args+=(--no-deps)
        command=(vendor/bin/phpstan analyse --memory-limit=1G --no-progress)
        ;;
    integration)
        "${compose[@]}" up -d --wait mysql redis rabbitmq

        # documents_test is created by docker/mysql/init/01-test-database.sql when
        # the mysql-data volume is first initialised. The root password is random
        # and unknown, so an older volume cannot be repaired from here.
        if ! "${compose[@]}" exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -u"$MYSQL_USER" -e "USE documents_test"' >/dev/null 2>&1; then
            echo "run-tests: the account cannot use documents_test; the mysql-data volume predates docker/mysql/init. Recreate it (make staging-destroy)." >&2
            exit 1
        fi
        command=(php artisan test --testsuite=Feature,Integration)
        ;;
    build)
        exec "${compose[@]}" build tests
        ;;
    *)
        echo "usage: run-tests.sh build|unit|integration|lint|analyse" >&2
        exit 1
        ;;
esac

[[ "${SKIP_BUILD:-0}" == "1" ]] || "${compose[@]}" build tests
exec "${compose[@]}" "${run_args[@]}" tests "${command[@]}"
