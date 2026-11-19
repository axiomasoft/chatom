#!/usr/bin/env bash
# Rebuild accepted-base and candidate catalogs on this runner; machine profiles and baselines are local artifacts.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
base_ref="${1:?accepted baseline revision required}"
head_ref="${2:?candidate revision required}"
run="$(date -u +%Y%m%d%H%M%S)_$$_${RANDOM}"
out="$root/var/bench/nightly-$run"
mkdir -p "$out"
ln -s "$(cd "$root/../packman" && pwd -P)" "$out/packman"
worktrees=()
active_tree=''
active_project=''
# shellcheck disable=SC2329 # Invoked by the EXIT trap.
cleanup() {
  local code=$?
  if [[ -n "$active_tree" ]]; then docker compose -p "$active_project" -f "$active_tree/bench/compose.yaml" down -v || code=1; fi
  local tree
  for tree in "${worktrees[@]}"; do git -C "$root" worktree remove --force "$tree" || code=1; done
  rm -f "$out/packman"
  exit "$code"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
php "$root/bench/bin/host-profile.php" init "$out/host.local.json" "nightly-$run" 'Same-runner nightly catalog'
for side in base head; do
  ref="$base_ref"
  if [[ "$side" == head ]]; then ref="$head_ref"; fi
  tree="$out/$side-tree"
  git -C "$root" worktree add --detach "$tree" "$ref"
  worktrees+=("$tree")
  [[ -f "$tree/bench/compose.yaml" ]] || { echo 'Accepted revision predates the bench stand' >&2; exit 2; }
  active_tree="$tree"
  active_project="chatom-nightly-$run-$side"
  compose="docker compose -p $active_project -f $tree/bench/compose.yaml"
  make -C "$tree/bench" COMPOSE="$compose" up seed TIER=ci
  # shellcheck disable=SC2016 # Embedded PHP variables must remain literal to the shell.
  while read -r profile driver; do
    target=direct
    if [[ "$driver" == http ]]; then target=run; fi
    code=0
    make -C "$tree/bench" COMPOSE="$compose" "$target" PROFILE="$profile" TIER=ci REPS=3 RATE_SCALE=0.1 OUT="nightly-$side" || code=$?
    # make maps a command's nonzero exit to 2; inspect the retained summary rather than mistaking an unstable series for a crash.
    result="$tree/bench/results/nightly-$side/$profile.json"
    if [[ "$code" != 0 ]]; then
      # shellcheck disable=SC2016 # PHP variables must remain literal to the shell.
      php -r '$r=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); exit(($r["stable"] ?? true) === false && count($r["reps"] ?? []) === 5 ? 0 : 1);' "$result"
      echo "::warning::$profile remains unstable; its evidence is retained without retrying the comparison."
    fi
  done < <(php -r '$p=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); foreach($p["profiles"] as $r) {echo $r["id"]." ".$r["driver"]."\n";}' "$tree/bench/profiles.json")
  directory="$out/local/nightly-$run/ci/$side"
  mkdir -p "$directory"
  cp "$tree/bench/results/nightly-$side/"*.json "$directory/"
  mkdir -p "$out/raw-$side"
  cp -a "$tree/bench/results/." "$out/raw-$side/"
  php "$root/bench/ci/accept-baseline.php" "$directory" "$out/host.local.json" "$side"
  BENCH_HOST_CONFIG="$out/host.local.json" php "$root/bench/bin/baseline-manifest.php" "$directory"
  BENCH_HOST_CONFIG="$out/host.local.json" php "$root/bench/bin/verify-results.php" "$directory"
  docker compose -p "$active_project" -f "$tree/bench/compose.yaml" down -v
  active_tree=''
done
code=0
php "$root/bench/bin/compare.php" --gate=nightly --base="$out/local/nightly-$run/ci/base" --head="$out/local/nightly-$run/ci/head" --host-config="$out/host.local.json" --out="$out/comparison.json" || code=$?
if [[ "$code" == 78 ]]; then
  echo '::warning::Nightly evidence contains unstable profiles; comparison is inconclusive, no retry.'
  code=0
fi
exit "$code"
