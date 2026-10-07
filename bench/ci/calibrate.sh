#!/usr/bin/env bash
# Five predeclared A/A experiments. Each receipt remains immutable; no retry of a completed series.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
out="${1:?calibration artifact directory required}"
mkdir -p "$out"
php_bin="${BENCH_PHP:-php}"
fingerprint="$("$php_bin" "$root/bench/bin/source-fingerprint.php")"
for run in 1 2 3 4 5; do
  if [[ -e "$out/aa-$run.json" ]]; then
    # shellcheck disable=SC2016 # Validate the immutable completed experiment; never rerun it.
    "$php_bin" -r 'require $argv[1]."/vendor/autoload.php"; $e=json_decode(file_get_contents($argv[2]),true,flags:JSON_THROW_ON_ERROR); exit($e["candidate_sha256"] === $argv[3] && $e["host"] === Chatom\Bench\Results\Environment::host() ? 0 : 1);' "$root" "$out/aa-$run-environment.json" "$fingerprint"
    echo "CALIBRATION_RESUME: retaining completed experiment $run"
    continue
  fi
  echo "CALIBRATION_RUN=$run"
  receipt="$out/aa-$run.path"
  code=0
  BENCH_PR_THRESHOLD=0.20 BENCH_RECEIPT_PATH="$receipt" bash "$root/bench/ci/perf-smoke.sh" HEAD HEAD aa || code=$?
  [[ ( "$code" == 0 || "$code" == 1 ) && -s "$receipt" ]] || { echo "Calibration infrastructure failed (exit $code)" >&2; exit 2; }
  directory="$(cat "$receipt")"
  cp "$directory/comparison.json" "$out/aa-$run.json"
  # shellcheck disable=SC2016 # PHP variables are deliberately literal to the shell.
  "$php_bin" -r '$h=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); file_put_contents($argv[2],json_encode(["host"=>$h["host"],"candidate_sha256"=>$argv[3]],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");' "$directory/host.local.json" "$out/aa-$run-environment.json" "$fingerprint"
  cp "$directory/measurement-seconds.txt" "$out/aa-$run-seconds.txt"
  echo "CALIBRATION_EXIT=$code"
done
"$php_bin" "$root/bench/bin/calibration-summary.php" "$out"
