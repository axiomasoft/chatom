#!/usr/bin/env bash
# Actual PostgreSQL A/B control: only the candidate worktree receives the history N+1 patch.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
receipt="$(mktemp)"
trap 'unlink "$receipt"' EXIT
code=0
BENCH_NEGATIVE_CONTROL=1 BENCH_RECEIPT_PATH="$receipt" bash "$root/bench/ci/perf-smoke.sh" "${1:-HEAD}" "${1:-HEAD}" pr || code=$?
[[ "$code" == 1 && -s "$receipt" ]] || { echo 'Injected regression did not produce a measured FAIL receipt' >&2; exit 1; }
out="$(cat "$receipt")"
# shellcheck disable=SC2016 # PHP variables are deliberately literal to the shell.
php -r '$r=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); exit($r["exit"] === 1 && $r["profiles"]["D-HISTORY"]["status"] === "FAIL" ? 0 : 1);' "$out/comparison.json"
echo '[perf-sensitivity] injected history N+1 fails the actual paired PostgreSQL gate'
