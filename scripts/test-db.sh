#!/usr/bin/env bash
# Run Pest against one disposable database engine with streaming progress.
#
#   scripts/test-db.sh <pgsql|mysql> [pest arguments...]
#
# Environment:
#   DB_PARALLEL   worker processes (default 4); 0 runs serially in one process. Every worker gets its own database.
#   DB_FAST       1 (default) keeps the disposable data directory in tmpfs without fsync; 0 uses durable storage.
#   TEST_LOG_DIR  where the run output goes (default var/quality/test-db); follow it with `tail -f`. A serial run also
#                 writes the PHPUnit event log (`--log-events-text`), which ParaTest does not support.
#   Output ends with the ten slowest test files from the JUnit log, `<engine>-junit.xml`.
#   PHP_IMAGE_RUN PHP84 (default) or PHP85.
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

# shellcheck source=scripts/db-test-env.sh
source scripts/db-test-env.sh
trap db_cleanup EXIT
db_setup
db_use "$engine"

junit="$log_dir/$engine-junit.xml"
args=(php -d memory_limit=1G vendor/bin/pest --colors=never --log-junit "$junit")
if (( DB_PARALLEL > 1 )); then
    args+=(--parallel --processes="$DB_PARALLEL")
else
    : > "$events"
    args+=(--log-events-text "$events")
fi

printf 'engine=%s workers=%s output=%s\n' "$engine" "$DB_PARALLEL" "$output"
started=$SECONDS
status=0
"$runner" "${args[@]}" "$@" 2>&1 | tee "$output" || status=${PIPESTATUS[0]}
printf 'engine=%s exit=%s seconds=%s\n' "$engine" "$status" "$((SECONDS - started))"
# Slowest test files: what keeps a parallel run from finishing sooner.
if [[ -s "$junit" ]]; then php scripts/slowest-tests.php "$junit" 10 || true; fi
exit "$status"
