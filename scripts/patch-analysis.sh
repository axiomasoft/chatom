#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
package_dir=vendor/larastan/larastan
patch_files=(
    tools/quality/patches/larastan-instance-methods.patch
    tools/quality/patches/larastan-instance-methods-3.15.patch
)

# The source patch keeps builder instance forwarding distinct from Model::__callStatic.
# Refuse changed upstream bytes; an upgrade must qualify the patch and its controls.
for patch_file in "${patch_files[@]}"; do
    if git apply --reverse --check --directory="$package_dir" "$patch_file" 2>/dev/null; then
        exit 0
    fi
    if git apply --check --directory="$package_dir" "$patch_file" 2>/dev/null; then
        git apply --directory="$package_dir" "$patch_file"
        exit 0
    fi
done

printf 'Larastan source differs: qualify the instance-method patch before analysis.\n' >&2
exit 1
