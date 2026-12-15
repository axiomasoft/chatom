#!/usr/bin/env bash
# Docs platform-floor gate.
#
# The docs must never advertise a PHP or Laravel version below the floor the engine
# declares in packages/core/composer.json ("php": "^8.4", "illuminate/support":
# "^12.0|..."). Bump the floor and the forbidden set follows; this script needs no edit.
# A hit is "PHP <ver>" or "Laravel <ver>" with a lower version. The product name must be
# adjacent to the number, so file names like Resource.php are not false positives.
# CHANGELOG.md keeps history and is not scanned. docs/comparison.md quotes the floors of other
# packages and docs/upgrade.md the floors of the previous release, so both are skipped too.
set -euo pipefail

cd "$(dirname "$0")/../.."

manifest=packages/core/composer.json
php_floor=$(grep -oP '"php"\s*:\s*"[^"0-9]*\K[0-9]+\.[0-9]+' "$manifest" | head -1)
laravel_floor=$(grep -oP '"illuminate/support"\s*:\s*"[^"0-9]*\K[0-9]+' "$manifest" | head -1)

if [ -z "$php_floor" ] || [ -z "$laravel_floor" ]; then
    echo "[docs-php] FAIL: could not read the PHP or Laravel floor from $manifest" >&2
    exit 1
fi

php_major=${php_floor%%.*}
php_minor=${php_floor##*.}

# PHP: the same major with a lower minor, plus every lower major from 5.
php_patterns=()
for m in $(seq 0 $((php_minor - 1))); do php_patterns+=("${php_major}\\.${m}"); done
for maj in $(seq 5 $((php_major - 1))); do php_patterns+=("${maj}\\.[0-9]+"); done

# Laravel: every major from 5 up to the floor.
laravel_patterns=()
for maj in $(seq 5 $((laravel_floor - 1))); do laravel_patterns+=("${maj}"); done

join() { local IFS='|'; echo "$*"; }

files=$(git ls-files -- 'docs/*.md' 'packages/*/docs/*.md' 'packages/*/README.md' README.md UPGRADING.md \
    ':!docs/comparison.md' ':!docs/upgrade.md' ':!docs/reference/generated/qualification-1.0.0.md')

scan_hits() {
    local re=$1 file
    while IFS= read -r file; do
        [ -n "$file" ] || continue
        if [ "$file" = "docs/reference/performance.md" ]; then
            awk '
                /<!-- generated:performance-metadata -->/ { skip=1; next }
                /<!-- \/generated:performance-metadata -->/ { skip=0; next }
                !skip { print FILENAME ":" NR ":" $0 }
            ' "$file" | grep -Ei "$re" || true
        else
            grep -HnEi "$re" "$file" || true
        fi
    done <<< "$files"
}

hits=""
if [ ${#php_patterns[@]} -gt 0 ]; then
    php_re="(^|[^[:alnum:]_])php([[:space:]]+version)?[[:space:]]*([><=^~]+[[:space:]]*)?($(join "${php_patterns[@]}"))([^[:digit:]]|$)"
    hits+=$(scan_hits "$php_re")$'\n'
fi
laravel_re="(^|[^[:alnum:]_])laravel[[:space:]]+([><=^~]+[[:space:]]*)?($(join "${laravel_patterns[@]}"))(\\.[0-9x*]+)*([^[:digit:].]|$)"
hits+=$(scan_hits "$laravel_re")
hits=$(echo "$hits" | sed '/^$/d')

if [ -n "$hits" ]; then
    echo "[docs-php] FAIL: docs mention a platform below the floor (PHP ${php_floor}, Laravel ${laravel_floor}):" >&2
    echo "$hits" | sed 's/^/  - /' >&2
    exit 1
fi

echo "[docs-php] OK: no docs mention PHP below ${php_floor} or Laravel below ${laravel_floor}."
