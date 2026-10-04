#!/usr/bin/env bash
# Audit each package lockfile. The release version lets path repositories resolve.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

shopt -s nullglob
for manifest in "$root"/packages/*/composer.json; do
    dir="$(dirname "$manifest")"
    printf '[audit] %s\n' "$(basename "$dir")"
    (
        cd "$dir"
        # --no-plugins: audit reads the lockfile and must not activate Pest.
        # packages/full has no allow-plugins entry, so the plugin check fails the install.
        # --no-plugins: the audit reads the lockfile. packages/full has no
        # allow-plugins entry, and its require-dev testkit pulls Pest, so a
        # normal composer command aborts before the advisory check.
        COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install -q --no-scripts --no-interaction --no-plugins
        composer audit --no-plugins
    )
done
