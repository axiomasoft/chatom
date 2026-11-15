<?php

declare(strict_types=1);

/*
 * One-off generator of tests/Fixtures/Ownership: the type-level target map the relocation guards read
 * (TargetMapConformanceTest), extracted from an external type inventory plus the amendment rows below, and the
 * initial shrink-only list of relocations still to do. It reads that inventory, so neither composer scripts nor
 * CI call it: CI reads the fixture, and the relocation items only ever shorten pending-relocation.json.
 *
 *   php scripts/ownership-target-map.php <target-map.json> [--pending]
 *
 * --pending also (re)writes pending-relocation.json: only before the first relocation, never after.
 */
$root = dirname(__DIR__);
$source = $argv[1] ?? null;

if (! is_string($source) || ! is_file($source)) {
    fwrite(STDERR, "usage: php scripts/ownership-target-map.php <target-map.json> [--pending]\n");
    exit(2);
}

$map = json_decode((string) file_get_contents($source), true, flags: JSON_THROW_ON_ERROR);
$fields = ['fqcn', 'owner', 'target', 'target_owner', 'target_path', 'target_marker', 'action', 'phase'];
$rows = array_map(static fn (array $row): array => array_intersect_key($row, array_flip($fields)), $map['types']);

// Internal types and one trait added in place (phase "P2" rows), kept where they are (FQCN unchanged).
$amended = static fn (string $fqcn, string $marker, string $action = 'new', string $phase = 'P2', string $owner = 'core', ?string $target = null): array => [
    'fqcn' => $fqcn, 'owner' => $owner, 'target' => $fqcn, 'target_owner' => 'core',
    'target_path' => $target ?? 'packages/core/src/'.str_replace('\\', '/', substr($fqcn, strlen('Chatom\\'))).'.php',
    'target_marker' => $marker, 'action' => $action, 'phase' => $phase,
];
$d31 = [
    $amended('Chatom\\Configuration\\Internal\\Sections\\HttpSection', 'internal'),
    $amended('Chatom\\Configuration\\Internal\\Sections\\TenancySection', 'internal'),
    $amended('Chatom\\Configuration\\Internal\\Settings\\HttpSettings', 'internal'),
    $amended('Chatom\\Configuration\\Internal\\Settings\\TenancySettings', 'internal'),
    $amended('Chatom\\Documents\\Internal\\Services\\MentionTarget', 'internal'),
    $amended('Chatom\\Messages\\Internal\\Data\\ContentRejection', 'internal'),
    $amended('Chatom\\Messages\\Internal\\Services\\RejectionReasons', 'internal'),
    $amended('Chatom\\Messages\\Internal\\Views\\FilelessMessages', 'internal'),
    $amended('Chatom\\Spaces\\Concerns\\CapturesTenantContext', 'SpiI'),
    $amended('Chatom\\Broadcasting\\Internal\\Services\\RealtimeOutboxFanout', 'internal', 'relocate', 'P3', 'broadcasting',
        'packages/core/src/Broadcasting/Internal/Services/RealtimeOutboxFanout.php'),
];
$known = array_column($rows, 'target');

foreach ($d31 as $row) {
    if (in_array($row['target'], $known, true)) {
        fwrite(STDERR, "D31 row {$row['target']} is already in the map\n");
        exit(1);
    }
}
$rows = [...$rows, ...$d31];

// The transition map of the API freeze corrected the marker of types the inventory classified before it.
$transition = json_decode((string) file_get_contents($root.'/tests/Fixtures/Api/transition-map.json'), true, flags: JSON_THROW_ON_ERROR);
$markers = array_column(array_filter($transition['types'], static fn (array $row): bool => is_string($row['target'] ?? null)), 'target_marker', 'target');
$corrected = [];

foreach ($rows as &$row) {
    if (isset($markers[$row['target']]) && $markers[$row['target']] !== $row['target_marker']) {
        $corrected[] = $row['target'];
        $row['target_marker'] = $markers[$row['target']];
    }
}
unset($row);
usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['target'] ?? $a['fqcn']), (string) ($b['target'] ?? $b['fqcn'])));

$encode = static fn (array $value): string => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
$directory = $root.'/tests/Fixtures/Ownership';

if (! is_dir($directory)) {
    mkdir($directory, 0755, true);
}
file_put_contents($directory.'/target-map.json', $encode([
    'schema' => 'chatom-target-map/v1',
    'source' => 'artifacts/inventory/target-map.json',
    'source_digest' => hash_file('sha256', $source),
    'baseline' => $map['baseline'],
    'amendments' => ['D28' => $corrected, 'D31' => array_column($d31, 'target')],
    'types' => $rows,
]));

if (in_array('--pending', $argv, true)) {
    // Types still awaiting relocation or retirement, including feature packages and core adapters.
    $pending = array_values(array_map(
        // A phase "P2" row was renamed in place and already holds its target FQCN; a phase "P3" close+move keeps its current FQCN until it moves.
        static fn (array $row): string => (string) ($row['phase'] === 'P3' ? $row['fqcn'] : $row['target']),
        array_filter($rows, static fn (array $row): bool => (
            ($row['phase'] === 'P3' && in_array($row['action'], ['relocate', 'close+move', 'retire'], true))
            || ($row['action'] !== 'retire' && ($row['target_owner'] !== 'core'
                || in_array($row['owner'], ['broadcasting', 'presence', 'search'], true)))
        )),
    ));
    $pending = array_values(array_unique($pending));
    sort($pending);
    file_put_contents($directory.'/pending-relocation.json', $encode(['max' => count($pending), 'pending' => $pending]));
}

echo 'ownership target map: '.count($rows).' types'.(isset($pending) ? ', '.count($pending).' pending' : '')."\n";
