#!/usr/bin/env bash
# Controlled negative controls use disposable copies and synthetic fixtures.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARTIFACT="${ROOT}/var/gate-sensitivity"
TMP="$(mktemp -d)"
cleanup() {
  rm -rf "$TMP"
}
trap cleanup EXIT

mkdir -p "$ARTIFACT"
log() { printf '[gate-sensitivity] %s\n' "$*"; }
fail() { log "FAIL: $*"; exit 1; }

log "commit=$(git -C "$ROOT" rev-parse HEAD)"

# GATE-PHPSTAN-BASELINE — reject higher counts and new keys, accept reductions
copy="$TMP/phpstan-baseline"
mkdir -p "$copy"
cat > "$copy/base.neon" <<'NEON'
parameters:
    ignoreErrors:
        -
            message: '#^Synthetic baseline fixture$#'
            identifier: guard.fixture
            count: 1
            path: packages/core/src/BaselineFixture.php
NEON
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
php "$ROOT/scripts/phpstan-baseline-guard.php" --baseline="$ROOT/phpstan-baseline.neon" --base=HEAD >/dev/null
log "GATE-PHPSTAN-BASELINE accepts the repository baseline"
if [[ "${1:-}" == --baseline-only ]]; then exit 0; fi

# GATE-QUALITY — independent disposable negative and positive tool fixtures.
php vendor/bin/pest tests/Arch/QualityPolicyTest.php tests/Unit/Quality/MutationPlanTest.php tests/Unit/Quality/MutationReportTest.php > "$ARTIFACT/p12-php.log" 2>&1 || { cat "$ARTIFACT/p12-php.log"; fail "GATE-QUALITY PHP controls"; }
pnpm build > "$ARTIFACT/p12-build.log" 2>&1 || { cat "$ARTIFACT/p12-build.log"; fail "GATE-QUALITY JS fixture preparation"; }
node --test tests/Quality/js-quality.test.mjs > "$ARTIFACT/p12-js.log" 2>&1 || { cat "$ARTIFACT/p12-js.log"; fail "GATE-QUALITY JS controls"; }
php scripts/bc-check.php --mode=self-test > "$ARTIFACT/p12-bc.log" 2>&1 || { cat "$ARTIFACT/p12-bc.log"; fail "GATE-QUALITY BC controls"; }
log "GATE-QUALITY strict/public traits/history/MSI/missing reports/Knip/public any/BC controls green"
if [[ "${1:-}" == --p12-only ]]; then exit 0; fi

# GATE-OWNERSHIP — strict negative fixtures, with no baseline mode
copy="$TMP/ownership"
mkdir -p "$copy"
vendor/bin/pest "$ROOT/tests/Arch/OwnershipGateTest.php" --filter 'negative control' > "$copy/fixtures.log" 2>&1
log "GATE-OWNERSHIP rejects foreign npm/namespace, overlapping tables, orphan commands and unresolved facts"
[[ ! -e "$ROOT/tests/Arch/ownership-baseline.json" ]] || fail "GATE-OWNERSHIP baseline must be absent"

# GATE-RESIDUE — mutate disposable sources and invoke the live gate
copy="$TMP/residue"
vendor/bin/pest "$ROOT/tests/Arch/CoreCompanionResidueTest.php" > "$ARTIFACT/residue-positive.log" 2>&1
mkdir -p "$copy/packages/core"
cp -a "$ROOT/packages/core/src" "$copy/packages/core/src"
cp "${CHATOM_CORE_RESIDUE_MANIFEST:-$ROOT/tests/Arch/core-companion-residue.json}" "$copy/base.json"
residue_reject() {
  local mutation="$1" expected="$2"
  if CHATOM_CORE_RESIDUE_ROOT="$copy" CHATOM_CORE_RESIDUE_MANIFEST="$copy/manifest.json" CHATOM_CORE_RESIDUE_BASE_PATH="$copy/base.json" \
    vendor/bin/pest "$ROOT/tests/Arch/CoreCompanionResidueTest.php" > "$copy/$mutation.log" 2>&1; then
    fail "GATE-RESIDUE accepted $mutation"
  fi
  grep -q "$expected" "$copy/$mutation.log" || fail "GATE-RESIDUE $mutation failed for another reason"
  log "GATE-RESIDUE rejects $mutation"
}
cp "$copy/base.json" "$copy/manifest.json"
printf '\n// attachment unlisted mutation\n' >> "$copy/packages/core/src/ChatomServiceProvider.php"
residue_reject unlisted 'unlisted residue'
sed -i '$d' "$copy/packages/core/src/ChatomServiceProvider.php"
# The shipped inventory is empty (nothing left to shrink or grow), so the next controls mutate an inventory of their own:
# one sentinel residue line in a disposable source copy, listed with a limit of one.
sentinel='// attachment sentinel'
printf '%s\n' "$sentinel" >> "$copy/packages/core/src/ChatomServiceProvider.php"
php -r 'file_put_contents($argv[1], json_encode(["schema" => "chatom-core-residue/v1", "entries" => [["path" => "packages/core/src/ChatomServiceProvider.php", "pattern" => "~^// attachment sentinel$~", "max" => 1, "owner" => "P04.3"]]], JSON_THROW_ON_ERROR));' "$copy/base.json"
cp "$copy/base.json" "$copy/manifest.json"
CHATOM_CORE_RESIDUE_ROOT="$copy" CHATOM_CORE_RESIDUE_MANIFEST="$copy/manifest.json" CHATOM_CORE_RESIDUE_BASE_PATH="$copy/base.json" \
  vendor/bin/pest "$ROOT/tests/Arch/CoreCompanionResidueTest.php" > "$copy/sentinel.log" 2>&1 || { cat "$copy/sentinel.log"; fail "GATE-RESIDUE rejects its own listed sentinel"; }
log "GATE-RESIDUE accepts the listed sentinel"
php -r '$d=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); $d["entries"][0]["max"]++; file_put_contents($argv[2],json_encode($d,JSON_THROW_ON_ERROR));' "$copy/base.json" "$copy/manifest.json"
residue_reject grown 'residue inventory growth'
php -r '$d=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); $d["entries"][]=["path"=>"packages/core/src/Missing.php","pattern"=>"~attachment~","max"=>1,"owner"=>"P04.3"]; file_put_contents($argv[2],json_encode($d,JSON_THROW_ON_ERROR));' "$copy/base.json" "$copy/manifest.json"
residue_reject new-entry 'residue inventory growth'
cp "$copy/base.json" "$copy/manifest.json"
php -r '$d=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); $e=$d["entries"][0]; $p=$argv[2]."/".$e["path"]; $lines=file($p); foreach($lines as $i=>$line) {if(preg_match($e["pattern"],trim($line))) {unset($lines[$i]);}} file_put_contents($p,implode("",$lines));' "$copy/base.json" "$copy"
residue_reject stale 'residue count'
cp -a "$ROOT/packages/core/src/." "$copy/packages/core/src/"
printf '%s\n' "$sentinel" >> "$copy/packages/core/src/ChatomServiceProvider.php"
php -r '$d=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); $e=$d["entries"][0]; $p=$argv[2]."/".$e["path"]; foreach(file($p) as $line) {if(preg_match($e["pattern"],trim($line))) {$repeat=$line;break;}} file_put_contents($p,str_repeat($repeat,$e["max"]+1),FILE_APPEND);' "$copy/base.json" "$copy"
residue_reject excess-count 'residue count'

# GATE-PLUGIN — direct companion writes to core config fail
copy="$TMP/plugin-registration"
mkdir -p "$copy/packages/poll/src"
printf '<?php config(["chatom.drivers.search" => "leak"]);\n' > "$copy/packages/poll/src/Leaks.php"
if CHATOM_PLUGIN_ROOT="$copy" vendor/bin/pest "$ROOT/tests/Arch/PluginRegistrationTest.php" --filter 'only core writes' > "$copy/write.log" 2>&1; then
  fail "GATE-PLUGIN accepted a direct core config write"
fi
grep -q 'Leaks.php' "$copy/write.log" || fail "GATE-PLUGIN failed for another reason"
log "GATE-PLUGIN rejects direct companion config writes"

# GATE-API — an unmarked public type in a disposable tree must fail classification
copy="$TMP/api-gate"
mkdir -p "$copy"
# The owners catalogue (packages/core/composer.json) declares every source, resource and test root of the core and its
# modules, so the copy is the whole packages tree without installed or built artifacts.
tar -C "$ROOT" --exclude=node_modules --exclude=vendor --exclude=dist --exclude=var --exclude=.phpunit.cache -cf - packages | tar -C "$copy" -xf -
target="$copy/packages/core/src/Support/SensitivityProbe.php"
[[ ! -e "$target" ]] || fail "GATE-API probe path already exists"
cat > "$target" <<'PHP'
<?php

declare(strict_types=1);

namespace Chatom\Support;

final class SensitivityProbe {}
PHP
if php -r '
require $argv[1]."/vendor/autoload.php";
require $argv[2]."/packages/core/src/Support/SensitivityProbe.php";
$errors = Chatom\Tests\Arch\Support\ApiSurface::fromRoot($argv[2])->violations();
echo implode("\n", $errors)."\n";
exit($errors === [] ? 0 : 1);
' "$ROOT" "$copy" > "$copy/out.txt" 2>&1; then
  fail "GATE-API stayed green on an unclassified public type"
fi
grep -Fq 'R2 Chatom\Support\SensitivityProbe unclassified' "$copy/out.txt" || fail "GATE-API red for the wrong reason"
cp "$copy/out.txt" "$ARTIFACT/api-negative.log"
log "GATE-API red on unclassified probe"

# GATE-FIXTURE — parity negative control in manifest self-test
if vendor/bin/pest "$ROOT/tests/Integration/ContractFixtureParityTest.php" --filter "negative control" >/dev/null; then
  log "GATE-FIXTURE negative control passes"
else
  fail "GATE-FIXTURE negative control missing"
fi

# GATE-GOLDEN — REST/events/schema comparison and expected-only rename maps
bash "$ROOT/scripts/golden-sensitivity.sh"

# GATE-SUPPORT-MATRIX — PHP floor, live CI database image and MariaDB claims
php "$ROOT/scripts/support-matrix-gate.php" negative

# GATE-DB-KNOWN-RED — catalog deletion, nonexistent entries and empty JUnit
php "$ROOT/scripts/db-known-red-sensitivity.php"

# GATE-REGRESSION — baseline self-check must redden a mutated ledger
if bash "$ROOT/scripts/test-regression-baseline.sh" --self-check > "$ARTIFACT/regression-self-check.log" 2>&1; then
  log "GATE-REGRESSION self-check reddens mutated ledger"
else
  fail "GATE-REGRESSION self-check did not fail on mutation"
fi

# GATE-CONSUMER — unknown matrix row must not silently succeed: the row selector refuses it and selects nothing
if rows="$(php "$ROOT/scripts/consumer-matrix-rows.php" "$ROOT/tests/Consumer/matrix.json" cell-does-not-exist 2>/dev/null)"; then
  fail "GATE-CONSUMER unknown row unexpectedly resolved"
fi
[[ -z "$rows" ]] || fail "GATE-CONSUMER unknown row produced install targets"
log "GATE-CONSUMER unknown row is refused and produces zero install targets"

# GATE-GLOSSARY — retired vocabulary must redden the live gate
copy="$TMP/glossary"
mkdir -p "$copy"
vendor/bin/pest "$ROOT/tests/Arch/GlossaryTest.php" > "$ARTIFACT/glossary-positive.log" 2>&1
printf '<?php\n// %s%sRegistry\n' 'Pan' 'el' > "$copy/Injected.php"
if CHATOM_GLOSSARY_ROOT="$copy" vendor/bin/pest "$ROOT/tests/Arch/GlossaryTest.php" --filter='retired glossary names' > "$ARTIFACT/glossary-negative.log" 2>&1; then
  fail "GATE-GLOSSARY accepted a retired name"
fi
grep -q 'Injected.php:2 S02' "$ARTIFACT/glossary-negative.log" || fail "GATE-GLOSSARY failed for another reason"
log "GATE-GLOSSARY rejects injected retired vocabulary"

# GATE-BOUNDARY — architecture direction
vendor/bin/pest "$ROOT/tests/Arch/PackageBoundaryTest.php" >/dev/null
log "GATE-BOUNDARY core→companion import scan green"

# GATE-DB-GUARD — reject unsafe identities before any connection or destructive work.
vendor/bin/pest "$ROOT/tests/Unit/Testkit/TestDatabaseGuardTest.php" "$ROOT/tests/Unit/Testkit/TestDatabaseGuardWorkersTest.php" > "$ARTIFACT/db-guard.log" 2>&1 \
  || { cat "$ARTIFACT/db-guard.log"; fail "GATE-DB-GUARD controls"; }
log "GATE-DB-GUARD unit receipts green"

# GATE-DOCS — current-claim gate detects broken link / stale symbol / bad command / target-as-current
if php "$ROOT/scripts/docs-claim-gate.php" negative >/dev/null; then
  log "GATE-DOCS negative controls redden on purpose"
else
  fail "GATE-DOCS negative controls did not fail closed"
fi

log "artifact=$ARTIFACT receipt written to plans finding gate-sensitivity.md"
printf 'last_run=%s\ncommit=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$(git -C "$ROOT" rev-parse HEAD)" > "$ARTIFACT/last-run.env"
