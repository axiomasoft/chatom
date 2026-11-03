#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

php8.4 vendor/bin/phpstan analyse --configuration=phpstan.public.neon.php --no-progress
php8.4 scripts/quality-policy.php --mode=public-types

# Keep fork analysis within a conservative shared-host memory budget; callers may supply their own.
export FORK_MEM_PER_PROC="${FORK_MEM_PER_PROC:-8589934592}"
type_report="$(mktemp "${TMPDIR:-/tmp}/chatom-type-coverage.XXXXXXXX.json")"
trap 'rm -f "$type_report"' EXIT
php8.4 vendor/bin/pest --type-coverage --min=99.5 --no-cache --type-coverage-json="$type_report"
php8.4 scripts/quality/TypeCoverageReport.php "$type_report"
