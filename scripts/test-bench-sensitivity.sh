#!/usr/bin/env bash
# Positive gate then N+1 in a disposable copy; preserve the owner's worktree byte for byte.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
php_bin="${BENCH_PHP:-php}"
out="$root/var/bench-sensitivity"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$out" "$tmp/repo"
ln -s "$(cd "$root/../packman" && pwd -P)" "$tmp/packman"
git -C "$root" status --porcelain > "$tmp/status-before"
tar -C "$root" --exclude=node_modules --exclude=__snapshots__ -cf - \
  composer.json phpunit.xml testbench.yaml tests packages vendor scripts \
  bench/bin bench/src bench/schema bench/profiles.json bench/baselines/ci bench/negative-controls docs/reference/performance.md \
  | tar -C "$tmp/repo" -xf -
(cd "$tmp/repo" && "$php_bin" vendor/bin/pest tests/Performance/QueryPathTest.php --filter=QRY-HISTORY-FIRST) > "$out/query-positive.log" 2>&1
(cd "$tmp/repo" && git apply "$root/bench/negative-controls/nplus1.patch")
code=0
(cd "$tmp/repo" && "$php_bin" vendor/bin/pest tests/Performance/QueryPathTest.php --filter=QRY-HISTORY-FIRST) > "$out/query-negative.log" 2>&1 || code=$?
[[ "$code" == 1 ]] || { echo "N+1 control returned $code, expected assertion failure" >&2; exit 1; }
grep -q 'QRY-HISTORY-FIRST' "$out/query-negative.log"
grep -Eq 'less than|LessThan|equal to 3' "$out/query-negative.log"
echo '[bench-sensitivity] N+1 fails QRY-HISTORY-FIRST budget'
if [[ "${DB_CONNECTION:-sqlite}" == pgsql ]]; then
  (cd "$tmp/repo" && "$php_bin" vendor/bin/pest tests/Performance/QueryPlan/NegativeControlTest.php) > "$out/index-negative.log" 2>&1
  echo '[bench-sensitivity] dropped history constraint fails PlanAssert; transaction rolls back'
else
  echo '[bench-sensitivity] index control requires PostgreSQL; SQLite query-count control completed'
fi
# Worked examples are negative controls of the numeric CLI gate, not fabricated PostgreSQL measurements. They run in the
# checkout itself (read-only: the final comparison proves it): the launcher controls resolve git revisions, which the
# disposable copy has no history for.
(cd "$root" && "$php_bin" vendor/bin/pest tests/Unit/Bench/CompareGateTest.php) > "$out/compare-controls.log" 2>&1
git -C "$root" status --porcelain > "$tmp/status-after"
cmp "$tmp/status-before" "$tmp/status-after"
echo '[bench-sensitivity] working tree unchanged'
