<?php

declare(strict_types=1);

const UPGRADE_GUIDE_SCRIPT = __DIR__.'/../../scripts/generate-upgrade-guide.php';
const UPGRADE_GUIDE_MAP = __DIR__.'/../Fixtures/Api/transition-map.json';

/**
 * @return array{int, string}
 */
function runUpgradeGuide(string ...$arguments): array
{
    $command = array_merge([PHP_BINARY, UPGRADE_GUIDE_SCRIPT], $arguments);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output];
}

it('keeps docs/upgrade.md equal to the generated section', function (): void {
    [$exit, $output] = runUpgradeGuide('--check');

    expect($exit)->toBe(0, $output);
});

it('lists every public row of the transition map in the generated section', function (): void {
    $map = json_decode((string) file_get_contents(UPGRADE_GUIDE_MAP), true, 512, JSON_THROW_ON_ERROR);
    [, $section] = runUpgradeGuide('--stdout');

    $missing = [];

    foreach ($map['types'] as $row) {
        $public = $row['target_marker'] !== 'internal' || $row['baseline'] !== null;

        if ($public && ! str_contains($section, '`'.($row['baseline'] ?? $row['target']).'`')) {
            $missing[] = $row['baseline'] ?? $row['target'];
        }
    }

    foreach ($map['members'] as $row) {
        if (! str_contains($section, '`'.$row['type'].'` | `'.$row['member'].'`')) {
            $missing[] = $row['type'].'::'.$row['member'];
        }
    }

    foreach ($map['platform'] as $row) {
        $key = (string) preg_replace('/^(config|command):/', '', $row['key']);

        if (! str_contains($section, '`'.$row['package'].'` | `'.str_replace('|', '\\|', $key).'`')) {
            $missing[] = $row['package'].':'.$row['key'];
        }
    }

    foreach ($map['surfaces'] as $row) {
        $text = (string) preg_replace(['/,\s*D\d+\b/', '/\s*\(D\d+\)/'], '', $row['row']);

        if (! str_contains($section, '- '.$text)) {
            $missing[] = $row['surface'].': '.$row['row'];
        }
    }

    expect($missing)->toBe([])
        ->and($section)->not->toContain('Internal\\')
        ->and($section)->not->toMatch('/\b(PLAN4|D\d{1,2}|P[1-4]\.\d+)\b/');
});

it('fails the check when the map has a row the guide lacks', function (): void {
    $map = json_decode((string) file_get_contents(UPGRADE_GUIDE_MAP), true, 512, JSON_THROW_ON_ERROR);
    $map['types'][] = ['baseline' => null, 'target' => 'Chatom\\Fixture\\ExtraType', 'marker' => null, 'target_marker' => 'Api', 'action' => 'new', 'phase' => 'P2', 'surface' => null, 'basis' => 'fixture', 'target_sha256' => null];
    $copy = tempnam(sys_get_temp_dir(), 'transition-map');
    file_put_contents($copy, json_encode($map, JSON_THROW_ON_ERROR));

    try {
        [$exit] = runUpgradeGuide('--check', '--map='.$copy);
    } finally {
        unlink($copy);
    }

    expect($exit)->toBe(1);
});

it('does not name 1.0.0-rc.1 as the compatibility boundary', function (): void {
    $policy = (string) file_get_contents(__DIR__.'/../../docs/reference/semver-policy.md');

    expect($policy)->not->toMatch('/(promise|SemVer applies)\s+(starts\s+)?(at|from)\s+`1\.0\.0-rc\.1`/')
        ->and($policy)->toContain('starts at `1.0.0`');
});
