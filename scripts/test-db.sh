#!/usr/bin/env bash
# Run Pest against one disposable database engine with streaming progress.
#
#   scripts/test-db.sh <pgsql|mysql> [pest arguments...]
#
# Environment:
#   DB_PARALLEL   worker processes (default 4; about 12 is the most that still helps: the longest test file sets the time); 0 runs serially in one process. Every worker gets its own database.
#   DB_FAST       1 (default) disables database durability for speed; 0 keeps server durability defaults.
#   DB_TMPFS      1 keeps disposable data in RAM; 0 uses disk (default DB_FAST).
#                 DB_FAST=0 DB_TMPFS=1 uses RAM with normal server durability.
#   TEST_LOG_DIR  where the run output goes (default var/quality/test-db); follow it with `tail -f`. A serial run also
#                 writes the PHPUnit event log (`--log-events-text`), which ParaTest does not support.
#   Output ends with the ten slowest test files from the JUnit log, `<engine>-junit.xml`.
#   PHP_IMAGE_RUN PHP84 (default) or PHP85.
#   TEST_DB_DIR   directory to run Pest in, relative to the repository (default `.`); `packages/testkit` runs that package's
#                 own suite against the database, with its own vendor/.
#   DB_KEEP       1 reuses long-lived containers instead of starting and removing them (see scripts/db-test-env.sh).
#   Prefer `scripts/t <engine> ...`, which sets these.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

engine="${1:-}"
case "$engine" in
    pgsql | mysql) shift ;;
    *) printf 'usage: %s <pgsql|mysql> [pest arguments...]\n' "$0" >&2; exit 2 ;;
esac

export DB_FAST="${DB_FAST:-1}"
export DB_ENGINES="$engine"
export DB_PARALLEL="${DB_PARALLEL:-4}"
log_dir="${TEST_LOG_DIR:-var/quality/test-db}"
runner="${PHP_IMAGE_RUN:-PHP84}"
mkdir -p "$log_dir"
output="$log_dir/$engine-output.log"
events="$log_dir/$engine-events.log"

# --keep runs share one long-lived container and one fixed database per engine: a second run on it waits instead of
# dropping the schema under the first one. Disposable runs own their container and need no lock.
if [[ "${DB_KEEP:-0}" == 1 ]]; then
    exec 9>"${TMPDIR:-/tmp}/chatom-keep-$engine.lock"
    if ! flock -n 9; then
        printf 'test-db: another --keep run is using chatom-keep-%s; waiting for it...\n' "$engine" >&2
        flock 9
    fi
fi

# shellcheck source=scripts/db-test-env.sh
source scripts/db-test-env.sh
trap db_cleanup EXIT
db_setup
db_use "$engine"

junit="$log_dir/$engine-junit.xml"
# Pest runs inside the container with the repository at /app, from TEST_DB_DIR; the log paths stay repo-relative on the host.
junit_run="/app/$junit"
events_run="/app/$events"
args=(php -d memory_limit=1G vendor/bin/pest --colors=never --log-junit "$junit_run")
if (( DB_PARALLEL > 1 )); then
    args+=(--parallel --processes="$DB_PARALLEL")
else
    : > "$events"
    args+=(--log-events-text "$events_run")
fi

printf 'engine=%s workers=%s output=%s\n' "$engine" "$DB_PARALLEL" "$output"
started=$SECONDS
status=0
(cd "${TEST_DB_DIR:-.}" && "$runner" "${args[@]}" "$@") 2>&1 | tee "$output" || status=${PIPESTATUS[0]}
printf 'engine=%s exit=%s seconds=%s\n' "$engine" "$status" "$((SECONDS - started))"
if [[ "$status" != 0 && -n "${DB_ENGINE_IDS[$engine]:-}" ]]; then
    docker logs "${DB_ENGINE_IDS[$engine]}" > "$log_dir/$engine-server.log" 2>&1 || true
    docker inspect --format '{{json .State}}' "${DB_ENGINE_IDS[$engine]}" > "$log_dir/$engine-server-state.json" || true
fi
# Slowest test files: what keeps a parallel run from finishing sooner.
if [[ -s "$junit" ]]; then php "$DB_REPO_ROOT/scripts/slowest-tests.php" "$DB_REPO_ROOT/$junit" 10 || true; fi
exit "$status"
