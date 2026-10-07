#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
if [ "$#" != 1 ] || [[ "$1" != --packages=* ]]; then
    printf 'Usage: test-quality-packages.sh --packages=all|owner,owner\n' >&2
    exit 2
fi
export CHATOM_TEST_PACKAGES="${1#--packages=}"
unset CHATOM_TEST_SUITE
exec bash "$ROOT/scripts/test-packages.sh"
