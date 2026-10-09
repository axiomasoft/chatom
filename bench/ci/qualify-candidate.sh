#!/usr/bin/env bash
# Release qualification: exactly one historical qualification and one candidate comparison. No retry loop.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
php_bin="${BENCH_PHP:-php}"
candidate="${1:?frozen candidate SHA required}"
evidence="${2:?evidence directory required}"
[[ "$candidate" =~ ^[0-9a-f]{40}$ && "$(git -C "$root" rev-parse HEAD)" == "$candidate" ]] || exit 2
[[ -z "$(git -C "$root" status --porcelain -- . ':(exclude)plans')" ]] || { echo 'Source differs from frozen candidate' >&2; exit 2; }
[[ ! -e "$evidence" ]] || { echo 'Evidence already exists; completed measurements must never be repeated' >&2; exit 2; }
export BENCH_SMOKE_PROFILES='D-UNREAD D-REACTION-STORM D-SEND-MANY D-HISTORY'
# Validate both series before either can start measuring.
BENCH_PREFLIGHT_ONLY=1 BENCH_POLICY=qualification BENCH_PR_THRESHOLD=0.05 bash "$root/bench/ci/perf-smoke.sh" be3ca2c3 9278991e pr
BENCH_PREFLIGHT_ONLY=1 BENCH_POLICY=pr BENCH_PR_THRESHOLD=0.20 bash "$root/bench/ci/perf-smoke.sh" 2fe9b154 "$candidate" pr
mkdir -p "$evidence"
printf '%s\n' "$candidate" > "$evidence/frozen-candidate.txt"
for kind in historical candidate; do
  base=be3ca2c3; head=9278991e; policy=qualification; threshold=0.05
  if [[ "$kind" == candidate ]]; then base=2fe9b154; head="$candidate"; policy='pr'; threshold=0.20; fi
  code=0
  BENCH_POLICY="$policy" BENCH_PR_THRESHOLD="$threshold" BENCH_RECEIPT_PATH="$evidence/$kind.path" bash "$root/bench/ci/perf-smoke.sh" "$base" "$head" pr > "$evidence/$kind.log" 2>&1 || code=$?
  printf '%s\n' "$code" > "$evidence/$kind-launcher-exit.txt"
  [[ -s "$evidence/$kind.path" ]] || { echo 'Launcher failed before valid comparison evidence' >&2; exit 1; }
  directory="$(cat "$evidence/$kind.path")"
  cp "$directory/comparison.json" "$evidence/$kind-comparison.json"
  cp "$directory/comparison-exit.txt" "$evidence/$kind-comparison-exit.txt"
  # A failed historical series is retained, then stops qualification. Never rerun to turn it green.
  "$php_bin" "$root/bench/bin/check-qualification.php" "$evidence/$kind-comparison.json" "$evidence/$kind-comparison-exit.txt" "$policy" "$base" "$head"
  [[ "$code" == 0 || "$code" == 78 ]] || { echo 'Launcher/setup/cleanup failed despite comparator evidence' >&2; exit 1; }
done
[[ "$(git -C "$root" rev-parse HEAD)" == "$candidate" && -z "$(git -C "$root" status --porcelain -- . ':(exclude)plans')" ]] || { echo 'Source change invalidates frozen candidate' >&2; exit 1; }
