#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Upgrade guide generator: package installation and public contract changes from rc to 1.0.
 *
 * Reads tests/Fixtures/Api/transition-map.json and rewrites the text between the generated markers of
 * docs/upgrade.md. Internal types are not listed, and neither are the plan fields (basis, phase, decision ids).
 *
 *   --check        fail (exit 1) when docs/upgrade.md differs from the generated section
 *   --stdout       print the generated section instead of writing it
 *   --map=<path>   transition map to read (default tests/Fixtures/Api/transition-map.json)
 *   --doc=<path>   guide to update (default docs/upgrade.md)
 */
const UPGRADE_GUIDE_START = '<!-- generated:upgrade-map:start -->';
const UPGRADE_GUIDE_END = '<!-- generated:upgrade-map:end -->';

function upgradeGuideCell(string $value): string
{
    return str_replace(['|', "\n"], ['\\|', ' '], $value);
}

/** Plan decision ids are tooling vocabulary: `(D32)` and `, D35` never reach the user guide. */
function upgradeGuideProse(string $value): string
{
    return (string) preg_replace(['/,\s*D\d+\b/', '/\s*\(D\d+\)/'], '', $value);
}

function upgradeGuideCode(string $value): string
{
    return '`'.upgradeGuideCell($value).'`';
}

/**
 * @param  list<string>  $header
 * @param  list<list<string>>  $rows
 */
function upgradeGuideTable(array $header, array $rows): string
{
    $lines = ['| '.implode(' | ', $header).' |', '| '.implode(' | ', array_fill(0, count($header), '---')).' |'];

    foreach ($rows as $row) {
        $lines[] = '| '.implode(' | ', $row).' |';
    }

    return implode("\n", $lines)."\n";
}

function upgradeGuideValue(?string $encoded): string
{
    if ($encoded === null) {
        return '';
    }

    $decoded = json_decode($encoded, true);

    if (is_array($decoded)) {
        return implode(', ', array_map(static fn (mixed $item): string => (string) (is_scalar($item) ? $item : json_encode($item)), $decoded));
    }

    return is_scalar($decoded) ? (string) $decoded : $encoded;
}

/**
 * @param  array<string, mixed>  $map
 */
function upgradeGuideSection(array $map): string
{
    $out = "### Changes from `1.0.0-rc.1`\n\n"
        ."This section is generated from the API transition map. It lists every supported type, member, package, configuration key, command and wire surface that differs between `1.0.0-rc.1` and `1.0`; internal types are not listed.\n\n";

    $types = array_values(array_filter($map['types'], static fn (array $row): bool => $row['target_marker'] !== 'internal' || in_array($row['action'], ['close+move', 'retire'], true)));
    usort($types, static fn (array $a, array $b): int => strcmp((string) ($a['baseline'] ?? $a['target']), (string) ($b['baseline'] ?? $b['target'])));

    $groups = [
        'Added types' => ['new'],
        'Changed types' => ['change'],
        'Moved or renamed types' => ['move', 'move+change', 'rename'],
        'Closed or removed types' => ['close+move', 'retire'],
    ];

    foreach ($groups as $title => $actions) {
        $rows = [];

        foreach ($types as $row) {
            if (! in_array($row['action'], $actions, true)) {
                continue;
            }

            $rows[] = $row['baseline'] === null || $row['baseline'] === $row['target']
                ? [upgradeGuideCode((string) ($row['target'] ?? $row['baseline']))]
                : [upgradeGuideCode((string) $row['baseline']).' → '.($row['target_marker'] === 'internal' ? ($row['action'] === 'retire' ? 'removed' : 'closed (internal)') : upgradeGuideCode((string) ($row['target'] ?? 'removed')))];
        }

        if ($rows !== []) {
            $out .= "#### {$title}\n\n".upgradeGuideTable(['Type'], $rows)."\n";
        }
    }

    $members = $map['members'];
    usort($members, static fn (array $a, array $b): int => [$a['type'], $a['member']] <=> [$b['type'], $b['member']]);

    if ($members !== []) {
        $out .= "#### Members\n\n".upgradeGuideTable(
            ['Type', 'Member', 'Change'],
            array_map(static fn (array $row): array => [upgradeGuideCode($row['type']), upgradeGuideCode($row['member']), $row['change']], $members),
        )."\n";
    }

    $platform = ['Composer packages and providers' => [], 'Configuration' => [], 'Commands' => []];

    foreach ($map['platform'] as $row) {
        $key = (string) $row['key'];
        $target = match (true) {
            str_starts_with($key, 'config:') => 'Configuration',
            str_starts_with($key, 'command:') => 'Commands',
            default => 'Composer packages and providers',
        };
        $label = preg_replace('/^(config|command):/', '', $key);
        $platform[$target][] = [
            upgradeGuideCode((string) $row['package']),
            upgradeGuideCode((string) $label),
            $row['change'],
            upgradeGuideCode(upgradeGuideValue($row['to'])),
        ];
    }

    foreach ($platform as $title => $rows) {
        if ($rows === []) {
            continue;
        }

        sort($rows);
        $rows = array_map(static fn (array $row): array => $row[3] === '``' ? [...array_slice($row, 0, 3), ''] : $row, $rows);
        $out .= "#### {$title}\n\n".upgradeGuideTable(['Owner', 'Key', 'Change', 'Value in 1.0'], $rows)."\n";
    }

    $surfaceTitles = ['rest' => 'REST', 'events' => 'Events', 'js' => 'JavaScript clients', 'composer' => 'Composer', 'config' => 'Configuration', 'cli' => 'Commands', 'spi' => 'Extension contracts', 'schema' => 'Schema registry and package removal'];
    $bySurface = [];

    foreach ($map['surfaces'] as $row) {
        $bySurface[$row['surface']][] = $row['row'];
    }

    foreach ($surfaceTitles as $surface => $title) {
        if (! isset($bySurface[$surface])) {
            continue;
        }

        $out .= "#### {$title}\n\n".implode("\n", array_map(static fn (string $row): string => '- '.upgradeGuideProse($row), $bySurface[$surface]))."\n\n";
    }

    return rtrim($out)."\n";
}

/**
 * @return array{string, string, string} text before the start marker, generated text, text after the end marker
 */
function upgradeGuideSplit(string $doc): array
{
    $start = strpos($doc, UPGRADE_GUIDE_START);
    $end = strpos($doc, UPGRADE_GUIDE_END);

    if ($start === false || $end === false || $end < $start) {
        throw new RuntimeException('docs/upgrade.md has no generated:upgrade-map markers');
    }

    return [substr($doc, 0, $start + strlen(UPGRADE_GUIDE_START)), substr($doc, $start + strlen(UPGRADE_GUIDE_START), $end - $start - strlen(UPGRADE_GUIDE_START)), substr($doc, $end)];
}

$root = dirname(__DIR__);
$options = ['check' => false, 'stdout' => false, 'map' => $root.'/tests/Fixtures/Api/transition-map.json', 'doc' => $root.'/docs/upgrade.md'];

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--check') {
        $options['check'] = true;
    } elseif ($argument === '--stdout') {
        $options['stdout'] = true;
    } elseif (preg_match('/^--(map|doc)=(.+)$/', $argument, $m) === 1) {
        $options[$m[1]] = $m[2];
    } else {
        fwrite(STDERR, "unknown argument: {$argument}\n");
        exit(2);
    }
}

$map = json_decode((string) file_get_contents($options['map']), true, 512, JSON_THROW_ON_ERROR);
$section = "\n\n".upgradeGuideSection($map)."\n";

if ($options['stdout']) {
    echo $section;
    exit(0);
}

[$before, $current, $after] = upgradeGuideSplit((string) file_get_contents($options['doc']));

if ($options['check']) {
    if ($current !== $section) {
        fwrite(STDERR, "docs/upgrade.md is out of date with the transition map: run composer docs:upgrade\n");
        exit(1);
    }

    echo "docs/upgrade.md matches the transition map\n";
    exit(0);
}

file_put_contents($options['doc'], $before.$section.$after);
echo "docs/upgrade.md updated\n";
