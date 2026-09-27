<?php

declare(strict_types=1);

/** Build the normative P00.5 package and glossary maps from committed sources. */

$plan = dirname(__DIR__, 3);
$artifacts = $plan.'/artifacts';

/** @return list<array<string, string>> */
function csvRows(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException("Cannot read {$path}");
    }
    $header = fgetcsv($handle, escape: '');
    if ($header === false) {
        throw new RuntimeException("Missing CSV header: {$path}");
    }
    $rows = [];
    while (($values = fgetcsv($handle, escape: '')) !== false) {
        if ($values === [null] || $values === []) {
            continue;
        }
        $values = array_pad($values, count($header), '');
        $rows[] = array_combine($header, array_slice($values, 0, count($header)));
    }
    fclose($handle);

    return $rows;
}

/** @param list<array<string, string>> $rows */
function writeCsv(string $path, array $header, array $rows): void
{
    $handle = fopen($path, 'wb');
    if ($handle === false) {
        throw new RuntimeException("Cannot write {$path}");
    }
    fputcsv($handle, $header, escape: '', eol: "\n");
    foreach ($rows as $row) {
        fputcsv($handle, array_map(static fn (string $key): string => $row[$key] ?? '', $header), escape: '', eol: "\n");
    }
    fclose($handle);
}

/** @return list<array{from:string,to:string,surfaces:list<string>}> */
function glossaryRenames(string $path): array
{
    $markdown = file_get_contents($path);
    if ($markdown === false || ! preg_match('/<!-- chatom-glossary-v1 -->\s*```ya?ml\n(.*?)\n```/s', $markdown, $match)) {
        throw new RuntimeException('chatom-glossary-v1 block is missing');
    }
    $renames = [];
    preg_match_all(
        '/\{from:\s*([^,}]+),\s*to:\s*([^,}]+),\s*surfaces:\s*\[([^]]*)\]\}/',
        $match[1],
        $matches,
        PREG_SET_ORDER,
    );
    foreach ($matches as $rename) {
        $renames[] = [
            'from' => trim($rename[1], " \t\"'"),
            'to' => trim($rename[2], " \t\"'"),
            'surfaces' => array_map(
                static fn (string $value): string => trim($value, " \t\"'"),
                explode(',', $rename[3]),
            ),
        ];
    }
    foreach ($renames as $rename) {
        if ($rename['from'] === '' || $rename['to'] === '' || $rename['surfaces'] === []) {
            throw new RuntimeException('Incomplete glossary rename');
        }
    }

    return $renames;
}

$p02 = [];
foreach (csvRows($artifacts.'/P02-design/move-map-p02.csv') as $row) {
    if ($row['old_fqcn'] !== '' && $row['action'] !== 'new') {
        $p02[$row['old_fqcn']] = $row;
    }
}
$p03 = [];
foreach (csvRows($artifacts.'/P03-design/module-map-p03.csv') as $row) {
    if ($row['old_fqcn'] !== '') {
        $p03[$row['old_fqcn']] = $row;
    }
}

// D36: closed core first-segment set. The table is also the fallback rule set for fail-closed validation.
$moduleRules = array_fill_keys([
    'Actors', 'Agents', 'Audit', 'Authorization', 'Capabilities', 'Channels', 'Configuration',
    'Diagnostics', 'Documents', 'Errors', 'Events', 'Facades', 'Http', 'Internal', 'Members',
    'Mentions', 'Messages', 'Notifications', 'Operations', 'Outbox', 'Pins', 'Plugins',
    'Reactions', 'ReadState', 'Realtime', 'Repair', 'Schema', 'Spaces', 'Storage', 'Support',
    'Telemetry',
], true);
$coreRoots = array_fill_keys(['Chatom\\ChatomServiceProvider', 'Chatom\\Chatom', 'Chatom\\ChatManager'], true);

$catalog = json_decode((string) file_get_contents($plan.'/findings/P00/surface-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
$moveRows = [];
foreach ($catalog['types'] as $type) {
    $old = $type['fqcn'];
    $oldPackage = $type['package'];
    $p02row = $p02[$old] ?? null;
    $deleted = $oldPackage === 'push' || ($p02row !== null && $p02row['action'] === 'delete');

    $postP02 = $old;
    $newPackage = $oldPackage;
    $notes = [];
    if ($p02row !== null) {
        $postP02 = explode('|', $p02row['new_fqcn'])[0];
        $newPackage = explode('|', $p02row['new_package'])[0];
        if ($p02row['note'] !== '') {
            $notes[] = 'P02: '.$p02row['note'];
        }
        if ($p02row['action'] === 'split') {
            $notes[] = 'split: first destination retained by P00.5 contract';
        }
    }

    if ($deleted) {
        $moveRows[] = [
            'old_path' => $type['path'], 'old_fqcn' => $old, 'old_package' => $oldPackage,
            'new_package' => '', 'new_fqcn' => '', 'module' => '', 'action' => 'delete',
            'note' => implode('; ', $notes ?: ['removed by D20/P02']),
        ];
        continue;
    }

    $p03row = $p03[$postP02] ?? null;
    if ($p03row === null) {
        throw new RuntimeException("NO MODULE RULE: {$old} after P02 is {$postP02}");
    }
    $newFqcn = $p03row['new_fqcn'];
    $newPackage = $p03row['new_package'];
    if ($p03row['note'] !== '') {
        $notes[] = 'P03: '.$p03row['note'];
    }

    $module = '';
    if ($newPackage === 'core') {
        if (! isset($coreRoots[$newFqcn])) {
            if (! str_starts_with($newFqcn, 'Chatom\\')) {
                throw new RuntimeException("FOREIGN CORE ROOT: {$old} -> {$newFqcn}");
            }
            $relative = substr($newFqcn, strlen('Chatom\\'));
            $module = explode('\\', $relative)[0];
            if (! isset($moduleRules[$module])) {
                throw new RuntimeException("NO MODULE RULE: {$old} -> {$newFqcn}");
            }
        }
        if (str_contains($newFqcn, '\\Internal\\')) {
            $notes[] = 'P03 final Internal placement';
        }
    } elseif (str_starts_with($newFqcn, 'Chatom\\')) {
        $module = explode('\\', substr($newFqcn, strlen('Chatom\\')))[0];
    }
    if (in_array($newPackage, ['delivery', 'push'], true)) {
        throw new RuntimeException("FORBIDDEN PACKAGE: {$old} -> {$newPackage}");
    }

    $oldShort = substr($old, strrpos($old, '\\') + 1);
    $newShort = substr($newFqcn, strrpos($newFqcn, '\\') + 1);
    if ($p03row['action'] === 'merge') {
        $action = 'delete';
        $notes[] = 'merged into '.$newFqcn;
    } elseif (($p02row['action'] ?? '') === 'split' || ($p02row['action'] ?? '') === 'move+rename' || $p03row['action'] === 'move+rename') {
        $action = 'move+rename';
    } elseif ($newFqcn === $old && $newPackage === $oldPackage) {
        $action = 'keep';
    } elseif ($oldShort !== $newShort) {
        $action = 'move+rename';
    } else {
        $action = 'move';
    }

    $moveRows[] = [
        'old_path' => $type['path'], 'old_fqcn' => $old, 'old_package' => $oldPackage,
        'new_package' => $newPackage, 'new_fqcn' => $newFqcn, 'module' => $module,
        'action' => $action, 'note' => implode('; ', array_values(array_unique($notes))),
    ];
}
usort($moveRows, static fn (array $a, array $b): int => strcmp($a['old_fqcn'], $b['old_fqcn']));
writeCsv($artifacts.'/P00/move-map-packages.csv',
    ['old_path', 'old_fqcn', 'old_package', 'new_package', 'new_fqcn', 'module', 'action', 'note'],
    $moveRows,
);

$baseline = [];
foreach (csvRows($artifacts.'/P03-design/rename-rules-p03.csv') as $row) {
    $baseline[strtolower($row['from']).'>'.strtolower($row['to'])] = $row;
}
$acceptedSource = array_fill_keys([
    'panel', 'participants', 'voice', 'extensions', 'operationreceipt', 'panelregistry',
], 'D23');
$acceptedSource += array_fill_keys(['chatable', 'chatagent', 'userresolver'], 'D31');
$surfaceMap = [
    'php' => ['php-class'], 'db' => ['db-table', 'db-column'], 'wire' => ['wire'],
    'config' => ['config-key'], 'cli' => ['cli'],
];
$renameRows = [];
foreach (glossaryRenames($plan.'/root/glossary.md') as $rename) {
    $key = strtolower($rename['from']).'>'.strtolower($rename['to']);
    $base = $baseline[$key] ?? null;
    foreach ($rename['surfaces'] as $surface) {
        $targets = $surfaceMap[$surface] ?? [];
        if ($surface === 'php' && ctype_lower($rename['from'][0])) {
            $targets = ['php-method', 'php-param'];
        } elseif ($surface === 'ts') {
            $targets = [ctype_upper($rename['from'][0]) ? 'ts-type' : 'ts-field'];
        }
        foreach ($targets as $target) {
            $renameRows[] = [
                'surface' => $target, 'old' => $rename['from'], 'new' => $rename['to'],
                'scope_package' => '*',
                'source' => $base['source'] ?? $acceptedSource[strtolower($rename['from'])] ?? 'D35',
                'rule' => $base['match'] ?? 'exact',
            ];
        }
    }
}
usort($renameRows, static fn (array $a, array $b): int => [$a['surface'], $a['old'], $a['new']] <=> [$b['surface'], $b['old'], $b['new']]);
$unique = [];
foreach ($renameRows as $row) {
    $unique[implode("\0", $row)] = $row;
}
writeCsv($artifacts.'/P00/rename-map-glossary.csv',
    ['surface', 'old', 'new', 'scope_package', 'source', 'rule'],
    array_values($unique),
);

fwrite(STDOUT, sprintf("move-map=%d rename-map=%d\n", count($moveRows), count($unique)));
