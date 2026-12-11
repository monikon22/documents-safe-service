#!/usr/bin/env bash
# Runs a check inside the `tests` container (image target "dev", no bind
# mount) of the staging stack.
#
#   scripts/run-tests.sh unit|integration|lint|analyse
#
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

        # The init script only runs for a new mysql-data volume; this keeps
        # older volumes working. The account name comes from the env file.
        db_user="${DB_USERNAME:-$(read_var "$env_file" DB_USERNAME)}"
        [[ "$db_user" =~ ^[A-Za-z0-9_]+$ ]] || { echo "run-tests: unusable DB_USERNAME" >&2; exit 1; }
        "${compose[@]}" exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot' <<SQL
CREATE DATABASE IF NOT EXISTS documents_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
GRANT ALL PRIVILEGES ON documents_test.* TO '${db_user}'@'%';
SQL
        command=(php artisan test --testsuite=Feature,Integration)
        ;;
    *)
        echo "usage: run-tests.sh unit|integration|lint|analyse" >&2
        exit 1
        ;;
esac

"${compose[@]}" build tests
exec "${compose[@]}" "${run_args[@]}" tests "${command[@]}"
