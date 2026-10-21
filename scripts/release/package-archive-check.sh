#!/usr/bin/env bash
set -euo pipefail

usage() {
    echo 'usage: package-archive-check.sh [--candidate] <slug> [committed-ref]' >&2
    exit 2
}

candidate=0
if [[ "${1:-}" == --candidate ]]; then
    candidate=1
    shift
fi
[[ $# -ge 1 && $# -le 2 ]] || usage
slug="$1"
[[ "$slug" =~ ^[a-z0-9]+(-[a-z0-9]+)*$ ]] || usage
[[ "$candidate" -eq 0 || $# -eq 1 ]] || usage
ref="${2:-HEAD}"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"
package="packages/$slug"
temporary="$(mktemp -d "${TMPDIR:-/tmp}/chatom-package-archive.XXXXXXXX")"
trap 'rm -rf -- "$temporary"' EXIT

if [[ "$candidate" -eq 1 ]]; then
    [[ -f "$package/composer.json" && ! -L "$package" ]] || { echo "missing package: $slug" >&2; exit 1; }
    objects="$(git rev-parse --path-format=absolute --git-path objects)"
    export GIT_INDEX_FILE="$temporary/index"
    export GIT_OBJECT_DIRECTORY="$temporary/objects"
    export GIT_ALTERNATE_OBJECT_DIRECTORIES="$objects${GIT_ALTERNATE_OBJECT_DIRECTORIES:+:$GIT_ALTERNATE_OBJECT_DIRECTORIES}"
    export GIT_OPTIONAL_LOCKS=0
    mkdir -p "$GIT_OBJECT_DIRECTORY"
    git read-tree HEAD
    git -c core.fsmonitor=false add -A -- "$package/"
    tree="$(git write-tree)"
else
    tree="$(git rev-parse --verify --end-of-options "$ref^{commit}")"
fi

git archive --format=tar "$tree" -- "$package/" > "$temporary/archive.tar"
tar -tf "$temporary/archive.tar" > "$temporary/files"
invalid=0
manifest=0
source=0
license=0
readme=0
while IFS= read -r entry; do
    [[ "$entry" == "$package/"* ]] || continue
    entry="${entry#"$package/"}"
    [[ -n "$entry" ]] || continue
    echo "$entry"
    case "/$entry" in
        */tests|*/tests/*|*/js|*/js/*|*/node_modules|*/node_modules/*|*/vendor|*/vendor/*|*/.phpunit.cache|*/.phpunit.cache/*|*/phpunit.xml|*/testbench.yaml|*/infection.json5|*/composer-dependency-analyser.php)
            echo "forbidden archive entry: $entry" >&2
            invalid=1
            ;;
    esac
    case "$entry" in
        composer.json) manifest=1 ;;
        src/*) [[ "$entry" == */ ]] || source=1 ;;
        LICENSE) license=1 ;;
        README.md) readme=1 ;;
    esac
done < "$temporary/files"

for requirement in manifest source license readme; do
    if [[ "${!requirement}" -ne 1 ]]; then
        echo "missing required archive content: $requirement ($slug)" >&2
        invalid=1
    fi
done
[[ "$invalid" -eq 0 ]] || exit 1
echo "archive OK: $slug ($tree)" >&2
