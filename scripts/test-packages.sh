#!/usr/bin/env bash
# Each package uses its own manifest, autoloader and in-memory test database.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

selection="${CHATOM_TEST_PACKAGES-all}"
if [ "$selection" != all ]; then
    if [[ ! "$selection" =~ ^[a-z][a-z-]*(,[a-z][a-z-]*)*$ ]]; then
        printf 'Invalid package selection: %s\n' "$selection" >&2
        exit 2
    fi
    IFS=',' read -r -a selected <<< "$selection"
    for package in "${selected[@]}"; do
        if [ ! -f "$ROOT/packages/$package/composer.json" ]; then
            printf 'Unknown package: %s\n' "$package" >&2
            exit 2
        fi
    done
fi

ran=0
for dir in "$ROOT"/packages/*/; do
    package="$(basename "$dir")"
    # Only directories with a Composer manifest have a suite of their own.
    if [ ! -f "$dir/composer.json" ]; then
        continue
    fi
    if [ "$selection" != all ] && [[ ",$selection," != *",$package,"* ]]; then
        continue
    fi
    if [ ! -d "$dir/src" ]; then
        printf '[packages] %s: N/A (no source)\n' "$package"
        continue
    fi
    printf '[packages] %s\n' "$package"
    ran=$((ran + 1))
    (
        cd "$dir"
        COMPOSER_ROOT_VERSION="$(php -r '$m = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR); echo $m["extra"]["chatom"]["packages"][$argv[2]] ?? throw new RuntimeException("Unknown package version");' "$ROOT/composer.json" "$package")"
        export COMPOSER_ROOT_VERSION
        composer validate --no-interaction
        composer install --no-interaction --no-progress -q
        if [ -d tests ]; then
            if [ -z "${CHATOM_TEST_SUITE:-}" ]; then
                if [ -n "${CHATOM_PACKAGE_REPORT_DIR:-}" ]; then
                    report_dir="$CHATOM_PACKAGE_REPORT_DIR/$package"
                    mkdir -p "$report_dir"
                    composer test -- --list-tests-xml="$report_dir/inventory.xml"
                    composer test -- --colors=never --log-junit="$report_dir/junit.xml"
                else
                    composer test
                fi
            elif php -r '
                $path = is_file("phpunit.xml") ? "phpunit.xml" : "phpunit.xml.dist";
                if (!is_file($path)) {
                    exit(1);
                }
                $config = new DOMDocument;
                $config->load($path);
                foreach ($config->getElementsByTagName("testsuite") as $suite) {
                    if ($suite->getAttribute("name") === $argv[1]) {
                        exit(0);
                    }
                }
                exit(1);
            ' "$CHATOM_TEST_SUITE"; then
                composer test -- --testsuite="$CHATOM_TEST_SUITE"
            elif [ -d "tests/$CHATOM_TEST_SUITE" ]; then
                composer test -- "tests/$CHATOM_TEST_SUITE"
            fi
        else
            printf 'Source package has no test suite: %s\n' "$package" >&2
            exit 1
        fi
        if [ "$package" = core ]; then
            bash "$ROOT/scripts/deferred-checks.sh"
        else
            composer deps
        fi
    )
done

# A run that selected no package is a skipped gate, not a green one.
if [ "$ran" -eq 0 ]; then
    printf '[packages] no package ran (selection: %s)\n' "$selection" >&2
    exit 1
fi
