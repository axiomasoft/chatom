#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
patch_file=tools/quality/patches/larastan-instance-methods.patch
package_dir=vendor/larastan/larastan

# The source patch keeps builder instance forwarding distinct from Model::__callStatic.
# Refuse changed upstream bytes; an upgrade must qualify the patch and its controls.
if git apply --reverse --check --directory="$package_dir" "$patch_file" 2>/dev/null; then
    exit 0
fi
if ! git apply --check --directory="$package_dir" "$patch_file"; then
    printf 'Larastan source differs: qualify the instance-method patch before analysis.\n' >&2
    exit 1
fi
git apply --directory="$package_dir" "$patch_file"
