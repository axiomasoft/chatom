#!/usr/bin/env bash
# Commit-bound regression baseline (P02.3). Outside the default Pest suites.
# Classifies each REG-* subprocess as green / known-red / disproved-with-evidence /
# infrastructure-red / unclassified. A fingerprint change, unexpected pass, missing
# scenario, or unclassified outcome fails the baseline.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
export APP_ENV="${APP_ENV:-testing}"
export CHATOM_TEST_DESTRUCTIVE_OPT_IN="${CHATOM_TEST_DESTRUCTIVE_OPT_IN:-1}"

exec python3 "$ROOT/tests/Regression/run-baseline.py" "$@"
