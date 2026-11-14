#!/usr/bin/env bash
# Creates the databases of a parallel Pest run on a CI service container, one per worker.
#
#   scripts/ci-db-workers.sh <pgsql|mysql> <workers>
#
# TestDatabaseGuard names a worker's database after the base one: with CHATOM_TEST_DB_PER_PROCESS=1 and TEST_TOKEN=N,
# `<base>_test` becomes `<base>_wN_test` (scripts/db-test-env.sh creates the same names for the local runs).
#
#   DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD   the service container, as the tests read them
#   MYSQL_TEST_ROOT_PASSWORD                              MySQL only: the root password that may create and grant
set -euo pipefail

engine="${1:?usage: ci-db-workers.sh <pgsql|mysql> <workers>}"
workers="${2:?usage: ci-db-workers.sh <pgsql|mysql> <workers>}"

[[ "$workers" =~ ^[1-9][0-9]*$ ]] || { printf 'workers must be a positive number, got %q\n' "$workers" >&2; exit 2; }
[[ "${DB_DATABASE:?}" == *_test ]] || { printf 'DB_DATABASE=%s must end with _test\n' "$DB_DATABASE" >&2; exit 2; }

base="${DB_DATABASE%_test}"

for ((n = 1; n <= workers; n++)); do
    name="${base}_w${n}_test"
    case "$engine" in
        pgsql)
            PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d "$DB_DATABASE" -v ON_ERROR_STOP=1 -qc "CREATE DATABASE \"${name}\""
            ;;
        mysql)
            MYSQL_PWD="${MYSQL_TEST_ROOT_PASSWORD:?}" mysql -h "$DB_HOST" -P "$DB_PORT" -uroot -e "CREATE DATABASE \`${name}\`; GRANT ALL ON \`${name//_/\\_}\`.* TO '${DB_USERNAME}'@'%'; GRANT ALL ON \`${name//_/\\_}\\_test\\_%\`.* TO '${DB_USERNAME}'@'%'"
            ;;
        *)
            printf 'unknown engine: %s\n' "$engine" >&2
            exit 2
            ;;
    esac
    printf 'created %s\n' "$name"
done
