#!/usr/bin/env bash
# Each package uses its own manifest, autoloader and in-memory test database.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
for dir in "$ROOT"/packages/*/; do
    [ -d "$dir/src" ] || continue
    printf '[packages] %s\n' "$(basename "$dir")"
    (
        cd "$dir"
        composer install --no-interaction --no-progress -q
        composer test
        composer deps
    )
done
