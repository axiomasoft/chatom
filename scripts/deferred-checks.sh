#!/usr/bin/env bash
# Run core dependency analysis, honoring its deferral while Forum is bundled.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
check_id=p35-core-composer-deps
state="$(php -d display_errors=stderr -r '
    $entries = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    if (!is_array($entries) || !array_is_list($entries)) {
        throw new RuntimeException("Deferred checks ledger must be a list.");
    }
    $matches = array_values(array_filter($entries, static fn (stdClass $entry): bool => ($entry->id ?? null) === $argv[2]));
    if (count($matches) > 1) {
        throw new RuntimeException("Duplicate deferred check: ".$argv[2]);
    }
    if ($matches !== []) {
        $manifest = json_decode(file_get_contents($argv[3]), flags: JSON_THROW_ON_ERROR);
        if (!is_string($manifest->name ?? null) || $manifest->name === "") {
            throw new RuntimeException("Core manifest must declare a package name.");
        }
        $expected = [
            "package" => $manifest->name,
            "check" => "isolated-composer-resolution",
            "blocked_by" => "P3.6",
            "owner" => "package-migration",
            "required_by" => "G3",
        ];
        foreach ($expected as $field => $value) {
            if (($matches[0]->{$field} ?? null) !== $value) {
                throw new RuntimeException("Invalid ".$field." for deferred check: ".$argv[2]);
            }
        }
    }
    echo $matches[0]->status ?? "";
' "$ROOT/tests/Arch/deferred-checks.json" "$check_id" "$ROOT/packages/core/composer.json")"

if [ "$state" = deferred ] && [ -d "$ROOT/packages/core/modules/forum/src" ] && [ ! -f "$ROOT/packages/forum/composer.json" ]; then
    printf '[deferred] %s: deferred until Forum is extracted (tests/Arch/deferred-checks.json)\n' "$check_id"
    exit 0
fi

printf '[deferred] %s: running composer deps in packages/core\n' "$check_id"
cd "$ROOT/packages/core"
exec composer deps
