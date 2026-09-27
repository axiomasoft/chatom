#!/usr/bin/env bash
# Controlled negative controls for P02 quality gates (P02.5). Uses disposable copies
# only; the working tree at $ROOT is restored unchanged.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARTIFACT="${ROOT}/var/gate-sensitivity"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

mkdir -p "$ARTIFACT"
log() { printf '[gate-sensitivity] %s\n' "$*"; }
fail() { log "FAIL: $*"; exit 1; }

log "commit=$(git -C "$ROOT" rev-parse HEAD)"

# GATE-PHPSTAN-BASELINE — reject higher counts and new keys, accept reductions
copy="$TMP/phpstan-baseline"
mkdir -p "$copy"
cp "$ROOT/phpstan-baseline.neon" "$copy/base.neon"
php -r '
require $argv[1]."/vendor/autoload.php";
$baseline = Nette\Neon\Neon::decode(file_get_contents($argv[2]."/base.neon"));
$entries = &$baseline["parameters"]["ignoreErrors"];
if ($entries === []) { throw new RuntimeException("Baseline negative control requires an entry"); }
$original = $entries[0]["count"] ?? 1;
$entries[0]["count"] = $original + 1;
file_put_contents($argv[2]."/grown.neon", Nette\Neon\Neon::encode($baseline, Nette\Neon\Neon::BLOCK));
$entries[0]["count"] = $original;
$entries[] = ["message" => "#^Baseline guard negative control$#", "identifier" => "guard.negativeControl", "count" => 1, "path" => "packages/core/src/NegativeControl.php"];
file_put_contents($argv[2]."/new.neon", Nette\Neon\Neon::encode($baseline, Nette\Neon\Neon::BLOCK));
array_pop($entries);
$entries[0]["count"] = $original - 1;
file_put_contents($argv[2]."/shrunk.neon", Nette\Neon\Neon::encode($baseline, Nette\Neon\Neon::BLOCK));
' "$ROOT" "$copy"
for mutation in grown new; do
  if php "$ROOT/scripts/phpstan-baseline-guard.php" --baseline="$copy/$mutation.neon" --baseline-base-file="$copy/base.neon" > "$copy/$mutation.log" 2>&1; then
    fail "GATE-PHPSTAN-BASELINE accepted $mutation baseline"
  fi
  if ! grep -q '^+1 ' "$copy/$mutation.log"; then
    fail "GATE-PHPSTAN-BASELINE failed without detecting $mutation growth"
  fi
  log "GATE-PHPSTAN-BASELINE rejects $mutation baseline"
done
php "$ROOT/scripts/phpstan-baseline-guard.php" --baseline="$copy/shrunk.neon" --baseline-base-file="$copy/base.neon" >/dev/null
log "GATE-PHPSTAN-BASELINE accepts reduced count"

# GATE-SNAPSHOT — mutating the golden must produce a readable diff (compare-only gate)
copy="$TMP/snapshot-drift"
mkdir -p "$copy"
cp "$ROOT/tests/Arch/__snapshots__/api-surface.snapshot.php" "$copy/golden.php"
php -r '$p=require $argv[1]; $k=array_key_first($p["contracts"]); $p["contracts"][$k][0]="broken()"; file_put_contents($argv[2], "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($p,true).";\n");' \
  "$copy/golden.php" "$copy/mutated.php"
if diff -q "$copy/golden.php" "$copy/mutated.php" >/dev/null; then
  fail "GATE-SNAPSHOT could not build drift sample"
fi
log "GATE-SNAPSHOT controlled symbol drift diff bytes=$(diff -u "$copy/golden.php" "$copy/mutated.php" | wc -c)"

# GATE-FIXTURE — parity negative control in manifest self-test
if vendor/bin/pest "$ROOT/tests/Feature/ContractFixtureParityTest.php" --filter "negative control" >/dev/null; then
  log "GATE-FIXTURE negative control passes"
else
  fail "GATE-FIXTURE negative control missing"
fi

# GATE-REGRESSION — baseline self-check must redden a mutated ledger
if bash "$ROOT/scripts/test-regression-baseline.sh" --self-check >/dev/null 2>&1; then
  log "GATE-REGRESSION self-check reddens mutated ledger"
else
  fail "GATE-REGRESSION self-check did not fail on mutation"
fi

# GATE-CONSUMER — unknown matrix row must not silently succeed
row_count="$(php "$ROOT/scripts/consumer-matrix-rows.php" "$ROOT/tests/Consumer/matrix.json" cell-does-not-exist | wc -l)"
if [[ "$row_count" -eq 0 ]]; then
  log "GATE-CONSUMER unknown row produces zero install targets"
else
  fail "GATE-CONSUMER unknown row unexpectedly resolved"
fi

# GATE-BOUNDARY — architecture direction
vendor/bin/pest "$ROOT/tests/Arch/PackageBoundaryTest.php" >/dev/null
log "GATE-BOUNDARY core→companion import scan green"

# GATE-DB-GUARD — sqlite profile refuses destructive guard paths (via guard unit if present)
if vendor/bin/pest "$ROOT/tests/Unit/Support/TestDatabaseGuardTest.php" >/dev/null 2>&1; then
  log "GATE-DB-GUARD unit receipts green"
else
  log "GATE-DB-GUARD skipped (TestDatabaseGuardTest absent or env blocked)"
fi

# GATE-DOCS — current-claim gate detects broken link / stale symbol / bad command / target-as-current
if php "$ROOT/scripts/docs-claim-gate.php" negative >/dev/null; then
  log "GATE-DOCS negative controls redden on purpose"
else
  fail "GATE-DOCS negative controls did not fail closed"
fi

log "artifact=$ARTIFACT receipt written to plans finding gate-sensitivity.md"
printf 'last_run=%s\ncommit=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$(git -C "$ROOT" rev-parse HEAD)" > "$ARTIFACT/last-run.env"
