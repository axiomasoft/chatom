#!/usr/bin/env bash
# Documentation language gate.
#
# The published documentation is English-only, as in the rest of the axiomasoft ecosystem
# (AzGuard uses the same gate). Cyrillic text in a published page is a leak: untranslated
# prose or a stray copy of an internal note. Runtime translations (resources/lang) are not
# documentation and are not scanned.
set -euo pipefail

cd "$(dirname "$0")/../.."

# Tracked files only. Git pathspec wildcards cross directories, so docs/*.md is recursive.
leaked=$(git ls-files -z -- 'docs/*.md' 'packages/*/docs/*.md' 'packages/*/README.md' \
    README.md UPGRADING.md CHANGELOG.md ROADMAP.md CONTRIBUTING.md SECURITY.md SUPPORT.md \
    CODE_OF_CONDUCT.md | xargs -0 -r grep -lP '[\x{0400}-\x{04FF}]' || true)

if [ -n "$leaked" ]; then
    echo "[docs-language] FAIL: Cyrillic text in English documentation:" >&2
    echo "$leaked" | sed 's/^/  - /' >&2
    exit 1
fi

echo "[docs-language] OK: documentation is English-only."
