#!/usr/bin/env bash
# Audit each package lockfile. The release version lets path repositories resolve.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

shopt -s nullglob
audited=0
for manifest in "$root"/packages/*/composer.json; do
    dir="$(dirname "$manifest")"
    printf '[audit] %s\n' "$(basename "$dir")"
    audited=$((audited + 1))
    (
        cd "$dir"
        # --no-plugins: audit reads the lockfile and must not activate Pest.
        COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install -q --no-scripts --no-interaction --no-plugins
        composer audit --no-plugins
    )
done

# An audit over no package is a skipped gate, not a green one.
if [ "$audited" -eq 0 ]; then
    printf '[audit] no package manifest found\n' >&2
    exit 1
fi
