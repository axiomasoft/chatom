#!/usr/bin/env bash
# Inspect one committed package split locally, without changing HEAD, the index, branches or remotes.
set -euo pipefail

[[ $# -eq 1 && "$1" =~ ^[a-z][a-z0-9]*(-[a-z0-9]+)*$ ]] || {
    echo 'usage: split-dry-run.sh <slug>' >&2; exit 1;
}
slug="$1"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"
prefix="packages/$slug"
expected="$(php -r '
    $map = json_decode(file_get_contents("split.json"), true, flags: JSON_THROW_ON_ERROR);
    $entry = $map[$argv[1]] ?? throw new RuntimeException("Package is not in split.json");
    if (($entry["repo"] ?? null) !== "axiomasoft/chatom-".$argv[2]
        || ($entry["name"] ?? null) !== "axiomasoft/chatom".($argv[2] === "core" ? "" : "-".$argv[2])) {
        throw new RuntimeException("Invalid split identity");
    }
    echo $entry["name"];
' "$prefix" "$slug")"
ref="refs/split-dry-run/$slug"
if git show-ref --verify --quiet "$ref"; then
    echo "ref already exists; refusing to touch it: $ref" >&2
    exit 1
fi
split_sha=''
created=0
cleanup() {
    if [[ "$created" -eq 1 ]]; then
        git update-ref -d "$ref" "$split_sha"
    fi
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

if command -v splitsh-lite >/dev/null 2>&1; then
    split_sha="$(splitsh-lite --prefix="$prefix")"
else
    split_sha="$(git subtree split --quiet --prefix="$prefix" HEAD)"
fi
[[ "$split_sha" =~ ^[0-9a-f]{40}$ ]] || { echo 'split did not return a commit SHA' >&2; exit 1; }
git cat-file -e "$split_sha^{commit}"
# Compare-and-create refuses a competing run; compare-and-delete only removes the ref we created.
git update-ref "$ref" "$split_sha" 0000000000000000000000000000000000000000
created=1
git show "$ref:composer.json" | php -r '
    $manifest = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if (($manifest["name"] ?? null) !== $argv[1]) {
        throw new RuntimeException("Split root composer.json name does not match split.json");
    }
' "$expected"
printf 'ok %s %s %s\n' "$slug" "$split_sha" "$expected"
