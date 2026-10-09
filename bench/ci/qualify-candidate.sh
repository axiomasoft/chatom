#!/usr/bin/env bash
# Release qualification: one paired comparison of a frozen candidate against a base revision. No retry loop.
# Usage: qualify-candidate.sh <candidate-sha> <new-evidence-dir> <base-ref>
# BENCH_POLICY=qualification|pr (default qualification) and BENCH_PR_THRESHOLD (default 0.05 / 0.20) select the gate.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
php_bin="${BENCH_PHP:-php}"
candidate="${1:?frozen candidate SHA required}"
evidence="${2:?evidence directory required}"
base="${3:?base revision required}"
policy="${BENCH_POLICY:-qualification}"
case "$policy" in
  qualification) threshold="${BENCH_PR_THRESHOLD:-0.05}" ;;
  pr) threshold="${BENCH_PR_THRESHOLD:-0.20}" ;;
  *) echo "Unknown BENCH_POLICY: $policy" >&2; exit 2 ;;
esac
[[ "$candidate" =~ ^[0-9a-f]{40}$ && "$(git -C "$root" rev-parse HEAD)" == "$candidate" ]] || exit 2
[[ -z "$(git -C "$root" status --porcelain)" ]] || { echo 'Source differs from frozen candidate' >&2; exit 2; }
[[ ! -e "$evidence" ]] || { echo 'Evidence already exists; completed measurements must never be repeated' >&2; exit 2; }
export BENCH_SMOKE_PROFILES='D-UNREAD D-REACTION-STORM D-SEND-MANY D-HISTORY'
# Validate the series before it can start measuring.
BENCH_PREFLIGHT_ONLY=1 BENCH_POLICY="$policy" BENCH_PR_THRESHOLD="$threshold" bash "$root/bench/ci/perf-smoke.sh" "$base" "$candidate" pr
mkdir -p "$evidence"
printf '%s\n' "$candidate" > "$evidence/frozen-candidate.txt"
code=0
BENCH_POLICY="$policy" BENCH_PR_THRESHOLD="$threshold" BENCH_RECEIPT_PATH="$evidence/candidate.path" bash "$root/bench/ci/perf-smoke.sh" "$base" "$candidate" pr > "$evidence/candidate.log" 2>&1 || code=$?
printf '%s\n' "$code" > "$evidence/candidate-launcher-exit.txt"
[[ -s "$evidence/candidate.path" ]] || { echo 'Launcher failed before valid comparison evidence' >&2; exit 1; }
directory="$(cat "$evidence/candidate.path")"
cp "$directory/comparison.json" "$evidence/candidate-comparison.json"
cp "$directory/comparison-exit.txt" "$evidence/candidate-comparison-exit.txt"
# A failed series is retained and stops qualification. Never rerun to turn it green.
"$php_bin" "$root/bench/bin/check-qualification.php" "$evidence/candidate-comparison.json" "$evidence/candidate-comparison-exit.txt" "$policy" "$base" "$candidate"
[[ "$code" == 0 || "$code" == 78 ]] || { echo 'Launcher/setup/cleanup failed despite comparator evidence' >&2; exit 1; }
[[ "$(git -C "$root" rev-parse HEAD)" == "$candidate" && -z "$(git -C "$root" status --porcelain)" ]] || { echo 'Source change invalidates frozen candidate' >&2; exit 1; }
