<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiSurface;

/**
 * The code against the type-level target map (tests/Fixtures/Ownership/target-map.json, extracted from the
 * plan inventory with its source digest). Every type in the source roots of the ownership catalogue is a row of the map,
 * stands at its target path with its target marker, or is still to move: pending-relocation.json lists those, and the
 * list only shrinks. A type outside the map is a type-map amendment (a new D#) before the code, not a fixture edit.
 */
const TARGET_MAP_FIXTURES = __DIR__.'/../Fixtures/Ownership';

/**
 * pending-relocation.json at its first version: the 291 relocate, 3 close+move and 3 retire rows of phase "P3", and the
 * module and core adapter types changed in place (phase "P2") that still have to move (their row records that action).
 */
const TARGET_MAP_PENDING_CEILING = 318;

/** Whether a row is pending relocation work: a phase "P3" relocation or retirement, or a type whose target lies in a moved location. */
function targetMapMoves(array $row): bool
{
    return ($row['phase'] === 'P3' && in_array($row['action'], ['relocate', 'close+move', 'retire'], true))
        || ($row['action'] !== 'retire' && (str_starts_with((string) $row['target_path'], 'packages/core/modules/')
            || in_array($row['owner'], ['broadcasting', 'presence', 'search'], true)));
}

/** The FQCN the code holds for a row until it moves: a phase "P3" close+move renames it only then. */
function targetMapCurrent(array $row): ?string
{
    return $row['phase'] === 'P3' ? $row['fqcn'] : $row['target'];
}

/** @return array{types: list<array{fqcn: ?string, owner: ?string, target: ?string, target_owner: ?string, target_path: ?string, target_marker: ?string, action: string, phase: ?string}>, source_digest: string} */
function targetMap(): array
{
    return json_decode((string) file_get_contents(TARGET_MAP_FIXTURES.'/target-map.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array{max: int, pending: list<string>} */
function targetMapPending(): array
{
    return json_decode((string) file_get_contents(TARGET_MAP_FIXTURES.'/pending-relocation.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array{path: string, marker: string}> FQCN => repository-relative file and marker, as the code is */
function targetMapCode(): array
{
    $root = dirname(__DIR__, 2);
    $surface = ApiSurface::fromRoot($root);
    $code = [];

    foreach ($surface->types() as $fqcn => ['file' => $file]) {
        $class = $surface->classify($fqcn);
        $code[$fqcn] = [
            'path' => substr($file, strlen($root) + 1),
            'marker' => match (true) {
                $class['layer'] === 'api' => 'Api',
                $class['layer'] === 'spi' && $class['kind'] === 'implement' => 'SpiI',
                $class['layer'] === 'spi' => 'SpiC',
                default => 'internal',
            },
        ];
    }

    return $code;
}

it('places every type of the source roots where the target map says, or lists it as still to move', function (): void {
    $map = targetMap();
    $pending = targetMapPending()['pending'];
    $byTarget = $byCurrent = [];

    foreach ($map['types'] as $row) {
        if ($row['target'] !== null) {
            $byTarget[$row['target']] = $row;
        }

        if ($row['fqcn'] !== null) {
            $byCurrent[$row['fqcn']] = $row;
        }
    }
    $outside = $misplaced = [];

    foreach (targetMapCode() as $fqcn => ['path' => $path, 'marker' => $marker]) {
        if (in_array($fqcn, $pending, true)) {
            continue;
        }
        $row = $byTarget[$fqcn] ?? null;

        if ($row === null) {
            $outside[] = $fqcn;

            continue;
        }

        if ($row['target_path'] !== $path || $row['target_marker'] !== $marker) {
            $misplaced[] = "{$fqcn}: {$path} [{$marker}], the map says {$row['target_path']} [{$row['target_marker']}]";
        }
    }

    expect($outside)->toBe([], 'Types outside the target map: amend the type-map (new D#) before the code')
        ->and($misplaced)->toBe([]);
});

it('finds every type the map keeps or introduced before P3 in the code', function (): void {
    $code = targetMapCode();
    $missing = [];

    foreach (targetMap()['types'] as $row) {
        $present = $row['action'] !== 'retire' && ! ($row['phase'] === 'P3' && in_array($row['action'], ['new', 'relocate', 'close+move'], true));

        if ($present && ! isset($code[$row['target']])) {
            $missing[] = $row['target'];
        }
    }

    expect($missing)->toBe([]);
});

it('only shrinks the list of relocations still to do', function (): void {
    ['max' => $max, 'pending' => $pending] = targetMapPending();
    $rows = [];

    foreach (targetMap()['types'] as $row) {
        if (targetMapMoves($row) && targetMapCurrent($row) !== null) {
            $rows[targetMapCurrent($row)] = $row;
        }
    }
    $code = targetMapCode();
    $done = $foreign = [];

    foreach ($pending as $fqcn) {
        $row = $rows[$fqcn] ?? null;

        if ($row === null) {
            $foreign[] = $fqcn;

            continue;
        }

        // A type already at its target (or a retired one already gone) is done: its row leaves the list.
        $atTarget = $row['target'] !== null && ($code[$row['target']]['path'] ?? null) === $row['target_path'];
        $retired = $row['action'] === 'retire' && ! isset($code[$fqcn]);

        if ($atTarget || $retired) {
            $done[] = $fqcn;
        }
    }

    expect($pending)->toBe(array_values(array_unique($pending)))
        ->and(count($pending))->toBe($max, 'pending-relocation.json: max equals the length of the list')
        ->and($max)->toBeLessThanOrEqual(TARGET_MAP_PENDING_CEILING)
        ->and($foreign)->toBe([], 'Only types P3 moves or retires can be pending')
        ->and($done)->toBe([], 'Done relocations: remove them from pending-relocation.json and lower max');
});

it('pins the target map to the inventory it was extracted from', function (): void {
    $map = targetMap();

    expect($map['source_digest'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(array_count_values(array_map(static fn (array $row): string => $row['action'].' '.($row['phase'] ?? '-'), $map['types'])))
        ->toMatchArray(['relocate P3' => 291, 'close+move P3' => 3, 'retire P3' => 3]);
});
