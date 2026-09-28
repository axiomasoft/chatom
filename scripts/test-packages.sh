#!/usr/bin/env bash
# Each package uses its own manifest, autoloader and in-memory test database.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
COMPOSER_ROOT_VERSION="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["extra"]["chatom"]["release-version"];' "$ROOT/composer.json")"
export COMPOSER_ROOT_VERSION

for dir in "$ROOT"/packages/*/; do
    [ -d "$dir/src" ] || continue
    printf '[packages] %s\n' "$(basename "$dir")"
    (
        cd "$dir"
        composer install --no-interaction --no-progress -q
        if [ -d tests ]; then
            if [ -z "${CHATOM_TEST_SUITE:-}" ]; then
                composer test
            elif [ -d "tests/$CHATOM_TEST_SUITE" ]; then
                composer test -- --testsuite="$CHATOM_TEST_SUITE"
            fi
        fi
        composer deps
    )
done
