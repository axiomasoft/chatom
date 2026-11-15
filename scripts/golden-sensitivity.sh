#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
scratch="$(mktemp -d)"
trap 'php -r '\''$i=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1],FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST); foreach($i as $p){ if($p->isDir()){rmdir($p->getPathname());}else{unlink($p->getPathname());}} rmdir($argv[1]);'\'' "$scratch"' EXIT
mkdir -p var/gate-sensitivity
cp -a tests/Golden "$scratch/field"
php -r '$p=$argv[1];$v=json_decode(file_get_contents($p),true,flags:JSON_THROW_ON_ERROR);$v["status"]=418;file_put_contents($p,json_encode($v,JSON_PRETTY_PRINT)."\n");' "$scratch/field/rest/chatom.channels.index.success.json"
if CHATOM_GOLDEN_DIR="$scratch/field" php -d memory_limit=1G vendor/bin/pest tests/Golden/RestGoldenTest.php --filter='chatom\.channels\.index\.success' --colors=never > var/gate-sensitivity/golden-field.log 2>&1; then
  echo 'GATE-GOLDEN accepted changed status' >&2; exit 1
fi
grep -Eq '418|Failed asserting that two strings are identical' var/gate-sensitivity/golden-field.log
cp -a tests/Golden "$scratch/missing"
unlink "$scratch/missing/rest/chatom.channels.index.success.json"
if CHATOM_GOLDEN_DIR="$scratch/missing" php vendor/bin/pest tests/Golden/RestGoldenTest.php --filter='every route' --colors=never > var/gate-sensitivity/golden-missing.log 2>&1; then
  echo 'GATE-GOLDEN accepted uncovered route' >&2; exit 1
fi
grep -Eq 'chatom.channels.index.success' var/gate-sensitivity/golden-missing.log
cp -a tests/Golden "$scratch/map"
php -r '$p=$argv[1];$v=json_decode(file_get_contents($p),true,flags:JSON_THROW_ON_ERROR);$v["keys"]=["absent_key"=>"new_key"];file_put_contents($p,json_encode($v));' "$scratch/map/rename-map.json"
if php scripts/golden.php check-map --dir="$scratch/map" > var/gate-sensitivity/golden-dead-map.log 2>&1; then
  echo 'GATE-GOLDEN accepted dead map entry' >&2; exit 1
fi
grep -Eq 'Dead rename-map entry' var/gate-sensitivity/golden-dead-map.log
php -r '$p=$argv[1];$v=json_decode(file_get_contents($p),true,flags:JSON_THROW_ON_ERROR);$v=["schema"=>$v["schema"],"keys"=>["channel_id"=>"space_channel_id"],"values"=>[],"tables"=>[],"columns"=>[],"routes"=>[],"event_types"=>[]];file_put_contents($p,json_encode($v));' "$scratch/map/rename-map.json"
# apply-map refuses to write when CI is set; it writes only this disposable copy, and the CI-write control below keeps CI set.
env -u CI php scripts/golden.php apply-map --dir="$scratch/map"
php scripts/golden.php check-map --dir="$scratch/map"
grep -Eq 'space_channel_id' "$scratch/map/rest/chatom.messages.index.success.json"
if CHATOM_GOLDEN_DIR="$scratch/map" php -d memory_limit=1G vendor/bin/pest tests/Golden/RestGoldenTest.php --colors=never > var/gate-sensitivity/golden-applied-map.log 2>&1; then
  echo 'GATE-GOLDEN silently mapped actual output' >&2; exit 1
fi
grep -Eq 'space_channel_id' var/gate-sensitivity/golden-applied-map.log
if CI=true CHATOM_GOLDEN_UPDATE=1 CHATOM_GOLDEN_DIR="$scratch/map" php vendor/bin/pest tests/Golden/EventGoldenTest.php --colors=never > var/gate-sensitivity/golden-ci-write.log 2>&1; then
  echo 'GATE-GOLDEN allowed writing in CI' >&2; exit 1
fi
grep -Eq 'Golden writing is forbidden in CI' var/gate-sensitivity/golden-ci-write.log
echo 'GATE-GOLDEN: field drift, missing coverage, dead map, applied map and CI writing rejected'
