#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

php8.4 vendor/bin/phpstan analyse --configuration=phpstan.public.neon.php --no-progress
php8.4 scripts/quality-policy.php --mode=public-types
php8.4 vendor/bin/pest --type-coverage --min=99.5 --no-cache
