#!/usr/bin/env bash
# Runs a check inside the `tests` container (image target "dev", no bind
# mount) of the staging stack.
#
#   scripts/run-tests.sh build|unit|integration|lint|analyse
#
# build        Builds the test image (the tests service, target "dev").
#              Every other kind builds it first, unless SKIP_BUILD=1: the
#              aggregate Makefile targets (test, ci) build once and set it.
# unit         Unit suite, no services needed, serial.
# integration  Feature and Integration suites against MySQL (documents_test and
#              the per-worker documents_test_test_N), Redis database 15 and
#              RabbitMQ of the stack, in TEST_PROCESSES parallel workers.
# lint         pint --test
# analyse      phpstan
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

kind="${1:-}"
# TEST_PROCESSES: parallel worker processes of the integration run (default 2,
# 1 = serial). Each worker boots the framework and migrates a database of its
# own, and MySQL serialises that DDL, so more workers are slower on this
# suite (see decisions/STAGE_03B_DECISIONS.md). The unit suite is faster
# serially. The flags go before --testsuite: Symfony stops parsing at the
# first option the command does not know, and artisan test would then hand
# --parallel to plain PHPUnit.
processes="${TEST_PROCESSES:-2}"
parallel=()
if [[ "$processes" =~ ^[0-9]+$ && "$processes" -gt 1 ]]; then
    parallel=(--parallel "--processes=$processes")
fi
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

        # documents_test and the grant on `documents\_test%` (the per-process
        # databases of the parallel run) come from docker/mysql/init/*.sql when
        # the mysql-data volume is first initialised. The root password is random
        # and unknown, so an older volume cannot be repaired from here. Creating
        # and dropping a probe database checks both.
        if ! "${compose[@]}" exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -u"$MYSQL_USER" -e "USE documents_test; CREATE DATABASE IF NOT EXISTS documents_test_probe; DROP DATABASE documents_test_probe"' >/dev/null 2>&1; then
            echo "run-tests: the account cannot use documents_test or create documents_test_* databases; the mysql-data volume predates docker/mysql/init. Recreate it (make staging-destroy)." >&2
            exit 1
        fi
        command=(php artisan test "${parallel[@]}" --testsuite=Feature,Integration)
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
