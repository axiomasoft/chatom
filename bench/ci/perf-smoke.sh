#!/usr/bin/env bash
# One host, two disposable databases, seven balanced pairs. An inconclusive series is never retried.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
php_bin="${BENCH_PHP:-php}"
base_ref="${1:?base revision required}"
head_ref="${2:?head revision required}"
mode="${3:?pr or aa required}"
[[ "$mode" == pr || "$mode" == aa ]] || exit 2
# Profile ids are validated before any database, worktree or composer side effect.
read -r -a profiles <<< "${BENCH_SMOKE_PROFILES:-D-SEND-MANY D-HISTORY D-REACTION-STORM}"
[[ "${#profiles[@]}" -gt 0 ]] || { echo 'BENCH_SMOKE_PROFILES is empty' >&2; exit 2; }
# shellcheck disable=SC2016 # PHP source, not shell expansion.
"$php_bin" -r '
$catalog = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["profiles"];
$direct = array_column(array_filter($catalog, static fn (array $p): bool => ($p["driver"] ?? null) === "direct"), "id");
$unknown = array_diff(array_slice($argv, 2), $direct);
if ($unknown !== []) { fwrite(STDERR, "Unknown or non-direct bench profile: ".implode(", ", $unknown)."\n"); exit(2); }
' "$root/bench/profiles.json" "${profiles[@]}" || exit 2
run="$(date -u +%Y%m%d%H%M%S)_$$_${RANDOM}"
out="$root/var/bench/$mode-$run"
mkdir -p "$out/pairs"
ledger="$out/databases.txt"
base_tree="$root"
head_tree="$root"
worktrees=()
# shellcheck disable=SC2329 # Invoked by the EXIT trap.
cleanup() {
  local code=$?
  "$php_bin" "$root/bench/ci/databases.php" drop "$ledger" || code=1
  local tree
  for tree in "${worktrees[@]}"; do git -C "$root" worktree remove --force "$tree" || code=1; done
  exit "$code"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
if [[ "$mode" == pr ]]; then
  base_ref="$(git -C "$root" merge-base "$base_ref" "$head_ref")"
  base_tree="$out/base-tree"
  head_tree="$out/head-tree"
  git -C "$root" worktree add --detach "$base_tree" "$base_ref"
  worktrees+=("$base_tree")
  git -C "$root" worktree add --detach "$head_tree" "$head_ref"
  worktrees+=("$head_tree")
  for tree in "$base_tree" "$head_tree"; do
    [[ -f "$tree/bench/bin/direct.php" ]] || { echo 'Baseline revision predates the bench harness' >&2; exit 2; }
    # Both revisions use the same measurement code; only package sources and their dependencies vary.
    cp -a "$root/bench/src/." "$tree/bench/src/"
    cp -a "$root/bench/bin/." "$tree/bench/bin/"
    cp "$root/bench/profiles.json" "$tree/bench/profiles.json"
    (cd "$tree" && composer install --no-interaction --prefer-dist --no-progress)
  done
  if [[ "${BENCH_NEGATIVE_CONTROL:-0}" == 1 ]]; then
    git -C "$head_tree" apply "$root/bench/negative-controls/nplus1.patch"
  fi
else
  base_ref="$head_ref"
  [[ -f "$root/vendor/autoload.php" ]] || (cd "$root" && composer install --no-interaction --prefer-dist --no-progress)
fi
export DB_CONNECTION=pgsql APP_ENV=testing BENCH_PROFILE=0 BENCH_LIMITS_MODE=service XDEBUG_MODE=off
base_db="chatom_perf_${run}_base_bench"
head_db="chatom_perf_${run}_head_bench"
"$php_bin" "$root/bench/ci/databases.php" create "$ledger" "$base_db" "$head_db"
"$php_bin" "$root/bench/bin/host-profile.php" init "$out/host.local.json" "ci-$run" 'Same-job paired runner'
for side in base head; do
  tree="$base_tree"; db="$base_db"
  if [[ "$side" == head ]]; then tree="$head_tree"; db="$head_db"; fi
  DB_DATABASE="$db" "$php_bin" "$tree/bench/bin/direct.php" seed ci > "$out/seed-$side.log" 2>&1
  cp "$tree/bench/results/seed-ci.json" "$out/seed-$side.json"
done
start=$SECONDS
for pair in {1..7}; do
  # AB/BA/BA/AB/AB/BA/BA is fixed before measurement.
  sides=(base head)
  if [[ "$pair" == 2 || "$pair" == 3 || "$pair" == 6 || "$pair" == 7 ]]; then sides=(head base); fi
  for profile in "${profiles[@]}"; do
    for side in "${sides[@]}"; do
      tree="$base_tree"; db="$base_db"
      if [[ "$side" == head ]]; then tree="$head_tree"; db="$head_db"; fi
      relative="perf-$run/$profile/$pair/$side"
      echo "[perf-smoke] pair=$pair profile=$profile side=$side"
      DB_DATABASE="$db" "$php_bin" "$tree/bench/bin/direct.php" direct "$profile" --tier=ci --reps=1 --warmup=5 --duration=20 --out="$relative" > "$out/$profile-$pair-$side.log" 2>&1
      mkdir -p "$out/pairs/$profile/$pair"
      cp "$tree/bench/results/$relative/$profile.json" "$out/pairs/$profile/$pair/$side.json"
      mkdir -p "$out/raw/$profile/$pair/$side"
      cp -a "$tree/bench/results/$relative/raw/." "$out/raw/$profile/$pair/$side/"
    done
  done
done
printf '%s\n' "$((SECONDS-start))" > "$out/measurement-seconds.txt"
code=0
threshold_args=()
if [[ -n "${BENCH_PR_THRESHOLD:-}" ]]; then
  threshold_args+=("--threshold=$BENCH_PR_THRESHOLD")
elif [[ -f "$root/var/bench/calibration-policy.local.json" ]]; then
  threshold_args+=("--calibration-policy=$root/var/bench/calibration-policy.local.json")
fi
"$php_bin" "$root/bench/bin/compare.php" --gate=pr --pairs="$out/pairs" --host-config="$out/host.local.json" "${threshold_args[@]}" --out="$out/comparison.json" || code=$?
if [[ "$code" == 78 ]]; then
  echo '::warning::Performance comparison is INCONCLUSIVE; evidence retained, no retry.'
  code=0
fi
echo "[perf-smoke] evidence=$out"
if [[ -n "${BENCH_RECEIPT_PATH:-}" ]]; then printf '%s\n' "$out" > "$BENCH_RECEIPT_PATH"; fi
exit "$code"
