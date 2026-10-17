#!/usr/bin/env bash
# The release notes of a version: the `## [<version>]` section of the root CHANGELOG.md up to the next `## [`.
# (scripts/changelog-slice.php slices a package changelog by package name, not by version.)
#
#   bash scripts/release/release-notes.sh <version> [CHANGELOG.md]
#
# Exit 1 when the version has no section or its section is empty: a release without notes does not go out.
set -euo pipefail

version="${1:-}"
changelog="${2:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/CHANGELOG.md}"
[[ -n "$version" ]] || { echo 'usage: release-notes.sh <version> [CHANGELOG.md]' >&2; exit 1; }
[[ -f "$changelog" ]] || { echo "no changelog: $changelog" >&2; exit 1; }

notes="$(awk -v heading="## [$version]" '
    index($0, heading) == 1 { found = 1; next }
    found && /^## \[/ { exit }
    found { print }
' "$changelog")"

if [[ -z "$(tr -d '[:space:]' <<<"$notes")" ]]; then
    echo "CHANGELOG.md has no non-empty section for [$version]" >&2
    exit 1
fi
printf '%s\n' "$notes"
