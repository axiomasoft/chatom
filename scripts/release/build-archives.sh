#!/usr/bin/env bash
# The release archives: the Composer archives of axiomasoft/chatom (packages/core) and axiomasoft/chatom-testkit
# (packages/testkit) built by the same stage_package_archive as the consumer jobs (scripts/consumer-archive.sh), so a
# consumer receipt and a release record the same bytes for the same tree, the npm tarball of @axiomasoft/chatom, and
# SHA256SUMS over all of them. Running it twice on one tree gives the same hashes.
#
#   bash scripts/release/build-archives.sh <dir> [--composer-only]
#
# --composer-only skips the npm tarball (no built packages/core/dist needed): the Composer archives and their sums.
# Each version comes from extra.chatom.packages in composer.json; the npm tarball needs `pnpm build` to have produced dist/.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
destination="${1:-}"
composer_only=0
[[ -n "$destination" ]] || { echo 'usage: build-archives.sh <dir> [--composer-only]' >&2; exit 1; }
shift
for argument in "$@"; do
    case "$argument" in
        --composer-only) composer_only=1 ;;
        *) echo "unknown option: $argument" >&2; exit 1 ;;
    esac
done

mkdir -p "$destination"
ARTIFACTS="$(cd "$destination" && pwd)"
PACKAGE_VERSION="$(php -r 'echo json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)["extra"]["chatom"]["packages"]["core"] ?? "";' "$ROOT/composer.json")"
[[ -n "$PACKAGE_VERSION" ]] || { echo 'composer.json has no extra.chatom.packages.core' >&2; exit 1; }
export ROOT ARTIFACTS PACKAGE_VERSION

# shellcheck source=scripts/consumer-archive.sh
source "$ROOT/scripts/consumer-archive.sh"

# A previous run's files must not leak into this run's sums.
rm -f -- "$ARTIFACTS"/axiomasoft-chatom-*.zip "$ARTIFACTS"/axiomasoft-chatom-*.tgz "$ARTIFACTS/SHA256SUMS"

for manifest in "$ROOT"/packages/*/composer.json; do
  slug="$(basename "$(dirname "$manifest")")"
  artifact_basename="axiomasoft-chatom-$slug"
  [[ "$slug" != core ]] || artifact_basename=axiomasoft-chatom
  version="$(php -r '$m = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR); echo $m["extra"]["chatom"]["packages"][$argv[2]] ?? throw new RuntimeException("Missing package version");' "$ROOT/composer.json" "$slug")"
  PACKAGE_VERSION="$version" stage_package_archive "$(dirname "$manifest")" "$artifact_basename"
done

if [[ "$composer_only" -eq 0 ]]; then
    [[ -f "$ROOT/packages/core/dist/core/index.js" ]] || { echo 'packages/core/dist is not built: run `pnpm build` first' >&2; exit 1; }
    if command -v pnpm >/dev/null 2>&1; then pnpm_cmd=(pnpm); else pnpm_cmd=(corepack pnpm); fi
    "${pnpm_cmd[@]}" --dir "$ROOT/packages/core" pack --pack-destination "$ARTIFACTS" >/dev/null
fi

archives=()
while IFS= read -r archive; do archives+=("$archive"); done < <(cd "$ARTIFACTS" && LC_ALL=C ls -1 | grep -E '^axiomasoft-chatom.*\.(zip|tgz)$')
(cd "$ARTIFACTS" && sha256sum -- "${archives[@]}" > SHA256SUMS)
cat "$ARTIFACTS/SHA256SUMS"
