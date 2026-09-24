#!/usr/bin/env bash
# Regenerate the PHP public-surface golden (P02.4). Runs the generator twice and
# requires byte-identical output before accepting the write.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

export CHATOM_UPDATE_API_SNAPSHOT=1

vendor/bin/pest tests/Arch/PublicApiSnapshotTest.php --colors=never
first_hash="$(sha256sum tests/Arch/__snapshots__/api-surface.snapshot.php | awk '{print $1}')"

vendor/bin/pest tests/Arch/PublicApiSnapshotTest.php --colors=never
second_hash="$(sha256sum tests/Arch/__snapshots__/api-surface.snapshot.php | awk '{print $1}')"

if [[ "$first_hash" != "$second_hash" ]]; then
  echo "api-snapshot generator is non-deterministic ($first_hash vs $second_hash)" >&2
  exit 1
fi

echo "Golden updated: tests/Arch/__snapshots__/api-surface.snapshot.php"
