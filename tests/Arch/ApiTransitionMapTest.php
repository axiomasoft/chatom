<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiManifest;
use Chatom\Tests\Arch\Support\ApiManifestPlatform;
use Chatom\Tests\Arch\Support\ApiSurface;
use Chatom\Tests\TestCase;
use Illuminate\Foundation\Application;

uses(TestCase::class);

/**
 * API freeze gate: the machine diff of every php-api.json between baseline 1f3dd861
 * and the code equals tests/Fixtures/Api/transition-map.json in both directions. A change outside the map fails as
 * "extra" (revert it or amend the upgrade map with a decision, never just the fixture); a map row the code does not
 * carry out fails as "unfulfilled". The fixture is generated once by scripts/api-transition-map.php; CI only reads it.
 */
const API_TRANSITION_DIR = __DIR__.'/../Fixtures/Api';

const API_TRANSITION_SUPPORTED = ['Api', 'SpiC', 'SpiI'];

/** Packages of the baseline whose manifest left the repository: their code moved into the engine package. */
const API_TRANSITION_RETIRED_PACKAGES = ['broadcasting', 'presence', 'search'];

/**
 * Current reflection-derived manifest matching the schema of baseline-1f3dd861/*.json.
 *
 * @return array{types: array<string, array<string, mixed>>, platform: array<string, array<string, mixed>>}
 */
function apiTransitionHead(Application $app, string $root): array
{
    static $cached = null;

    if ($cached !== null) {
        return $cached;
    }

    // Match the shipped defaults recorded by the baseline manifests while keeping routes booted.
    $app['config']->set('chatom.route.endpoints', []);
    $app['config']->set('chatom.drivers.presence', 'array');
    $app['config']->set('chatom.drivers.search', 'null');

    $platform = ApiManifestPlatform::collect($app, $root);
    /** @var array<string, array<string, mixed>> $built */
    $built = json_decode(json_encode(
        (new ApiManifest(ApiSurface::fromRoot($root)))->build($platform),
        JSON_THROW_ON_ERROR,
    ), true, 512, JSON_THROW_ON_ERROR);

    $types = $outPlatform = [];

    foreach ($built as $package => $manifest) {
        foreach ($manifest['types'] ?? [] as $fqcn => $type) {
            $types[$fqcn] = $type + ['package' => $package];
        }
        $outPlatform[$package] = $manifest['platform'] ?? [];
    }
    ksort($types);
    ksort($outPlatform);

    return $cached = ['types' => $types, 'platform' => $outPlatform];
}

/**
 * Every supported type of a set of manifests, with its package.
 *
 * @param  list<string>  $files
 * @return array{types: array<string, array<string, mixed>>, platform: array<string, array<string, mixed>>}
 */
function apiTransitionLoad(array $files): array
{
    $types = $platform = [];

    foreach ($files as $file) {
        $manifest = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        foreach ($manifest['types'] as $fqcn => $type) {
            $types[$fqcn] = $type + ['package' => $manifest['package']];
        }
        $platform[$manifest['package']] = $manifest['platform'] ?? [];
    }
    ksort($types);
    ksort($platform);

    return ['types' => $types, 'platform' => $platform];
}

/** @param array<string, mixed> $type */
function apiTransitionMarker(array $type): string
{
    return $type['layer'] === 'api' ? 'Api' : ($type['spiKind'] === 'implement' ? 'SpiI' : 'SpiC');
}

/**
 * A type as comparable lines: "@<header>" plus "<group>.<member>" => signature.
 *
 * @param  array<string, mixed>  $type
 * @return array<string, string>
 */
function apiTransitionLines(array $type): array
{
    $lines = [];

    foreach (['kind', 'layer', 'spiKind', 'since', 'modifiers', 'extends', 'implements', 'package'] as $header) {
        $lines['@'.$header] = json_encode($type[$header] ?? null, JSON_THROW_ON_ERROR);
    }

    foreach (['methods', 'properties', 'constants', 'cases'] as $group) {
        foreach ($type[$group] ?? [] as $name => $signature) {
            $lines[$group.'.'.$name] = is_string($signature) ? $signature : json_encode($signature, JSON_THROW_ON_ERROR);
        }
    }

    return $lines;
}

/**
 * The platform section as comparable lines: "config:<key>", "command:<name>", "route:<method> <uri>", …
 *
 * @param  array<string, mixed>  $platform
 * @return array<string, string>
 */
function apiTransitionPlatformLines(array $platform): array
{
    $lines = [];

    foreach ($platform as $section => $value) {
        match ($section) {
            'config' => array_walk($value, static function (mixed $default, string $key) use (&$lines): void {
                $lines['config:'.$key] = json_encode($default, JSON_THROW_ON_ERROR);
            }),
            'commands' => array_walk($value, static function (array $command) use (&$lines): void {
                $lines['command:'.$command['name']] = $command['signature'];
            }),
            'routes' => array_walk($value, static function (array $route) use (&$lines): void {
                $lines['route:'.$route['method'].' '.$route['uri']] = $route['name'] ?? '';
            }),
            default => $lines[$section] = json_encode($value, JSON_THROW_ON_ERROR),
        };
    }

    return $lines;
}

/**
 * @param  array<string, string>  $before
 * @param  array<string, string>  $after
 * @return array<string, 'added'|'removed'|'changed'>
 */
function apiTransitionChanges(array $before, array $after): array
{
    $changes = [];

    foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
        $changes[$key] = match (true) {
            ! isset($before[$key]) => 'added',
            ! isset($after[$key]) => 'removed',
            $before[$key] !== $after[$key] => 'changed',
            default => null,
        };
    }

    return array_filter($changes);
}

/**
 * Lines that break the map: "extra …" for a change the map does not name, "unfulfilled …" for a row the code lacks.
 *
 * @param  array<string, mixed>  $map
 * @param  array{types: array<string, array<string, mixed>>, platform: array<string, array<string, mixed>>}  $baseline
 * @param  array{types: array<string, array<string, mixed>>, platform: array<string, array<string, mixed>>}  $head
 * @return list<string>
 */
function apiTransitionViolations(array $map, array $baseline, array $head): array
{
    $removed = array_diff_key($baseline['types'], $head['types']);
    $added = array_diff_key($head['types'], $baseline['types']);
    $changed = [];

    foreach (array_intersect_key($baseline['types'], $head['types']) as $fqcn => $type) {
        $changes = apiTransitionChanges(apiTransitionLines($type), apiTransitionLines($head['types'][$fqcn]));

        if ($changes !== []) {
            $changed[$fqcn] = $changes;
        }
    }

    $out = [];
    $leaves = $arrives = $reshaped = $markers = [];

    foreach ($map['types'] as $row) {
        $from = $row['baseline'];
        $to = $row['target'];
        $supportedTarget = in_array($row['target_marker'], API_TRANSITION_SUPPORTED, true);
        $label = "{$row['action']} ".($from ?? '∅').' -> '.($to ?? '∅');

        switch ($row['action']) {
            case 'change':
                if ($row['surface'] === 'members') {
                    $reshaped[$from] = true;
                    isset($changed[$from]) || $out[] = "unfulfilled {$label}: no member changed";
                } elseif (isset($changed[$from]) || ! isset($head['types'][$from])) {
                    $out[] = "unfulfilled {$label}: a behavior-only change altered the signature";
                }
                $markers[$from] = $row['target_marker'];

                break;
            case 'new':
                $arrives[$to] = true;
                isset($added[$to]) || $out[] = "unfulfilled {$label}: type missing";
                $markers[$to] = $row['target_marker'];

                break;
            default: // retire, close+move, move, rename, move+change
                $leaves[$from] = true;
                isset($removed[$from]) || $out[] = "unfulfilled {$label}: baseline type still supported";

                if ($to !== null && $supportedTarget) {
                    $arrives[$to] = true;
                    isset($added[$to]) || $out[] = "unfulfilled {$label}: target type missing";
                    $markers[$to] = $row['target_marker'];
                }
        }
    }

    // A reshaped or new type is pinned to its candidate surface: a later member, parent or package change is a map change.
    foreach ($map['types'] as $row) {
        $type = $head['types'][$row['target'] ?? ''] ?? null;

        if ($row['target_sha256'] !== null && $type !== null && hash('sha256', json_encode($type, JSON_THROW_ON_ERROR)) !== $row['target_sha256']) {
            $out[] = "extra surface {$row['target']}: differs from the pinned candidate (regenerate only with an upgrade-map row)";
        }
    }

    $allowed = [];

    foreach ($map['members'] as $row) {
        $allowed[$row['type']][$row['member']] = $row['change'];
        ($changed[$row['type']][$row['member']] ?? null) === $row['change']
            || $out[] = "unfulfilled member {$row['change']} {$row['type']} {$row['member']}";

        if (array_key_exists('to', $row)) {
            $candidate = apiTransitionLines($head['types'][$row['type']] ?? [])[$row['member']] ?? null;
            $candidate === $row['to']
                || $out[] = "extra member value {$row['type']} {$row['member']}: differs from the pinned candidate";
        }
    }

    foreach (array_keys($removed) as $fqcn) {
        isset($leaves[$fqcn]) || $out[] = "extra removed {$fqcn}";
    }

    foreach (array_keys($added) as $fqcn) {
        isset($arrives[$fqcn]) || $out[] = "extra added {$fqcn}";
    }

    foreach ($changed as $fqcn => $changes) {
        if (isset($reshaped[$fqcn])) {
            continue;
        }

        foreach ($changes as $member => $change) {
            ($allowed[$fqcn][$member] ?? null) === $change || $out[] = "extra {$change} {$fqcn} {$member}";
        }
    }

    foreach ($markers as $fqcn => $marker) {
        if (isset($head['types'][$fqcn]) && apiTransitionMarker($head['types'][$fqcn]) !== $marker) {
            $out[] = "extra marker {$fqcn}: map {$marker}, code ".apiTransitionMarker($head['types'][$fqcn]);
        }
    }

    $platform = [];

    foreach (array_unique([...array_keys($baseline['platform']), ...array_keys($head['platform'])]) as $package) {
        $changes = apiTransitionChanges(apiTransitionPlatformLines($baseline['platform'][$package] ?? []), apiTransitionPlatformLines($head['platform'][$package] ?? []));

        foreach ($changes as $key => $change) {
            $platform["{$package} {$key}"] = $change;
        }
    }

    $declared = [];

    foreach ($map['platform'] as $row) {
        $declared["{$row['package']} {$row['key']}"] = $row['change'];
        $now = apiTransitionPlatformLines($head['platform'][$row['package']] ?? [])[$row['key']] ?? null;
        $now === $row['to'] || $out[] = "extra platform value {$row['package']} {$row['key']}: map ".($row['to'] ?? '∅').', code '.($now ?? '∅');
        ($platform["{$row['package']} {$row['key']}"] ?? null) === $row['change']
            || $out[] = "unfulfilled platform {$row['change']} {$row['package']} {$row['key']}";
    }

    foreach ($platform as $key => $change) {
        ($declared[$key] ?? null) === $change || $out[] = "extra platform {$change} {$key}";
    }

    sort($out);

    return $out;
}

/** @return array<string, mixed> */
function apiTransitionMap(): array
{
    return json_decode((string) file_get_contents(API_TRANSITION_DIR.'/transition-map.json'), true, 512, JSON_THROW_ON_ERROR);
}

it('describes the baseline it diffs against', function (): void {
    $map = apiTransitionMap();
    $files = glob(API_TRANSITION_DIR.'/baseline-1f3dd861/*.json') ?: [];
    // The manifests of today's packages plus those that retired into the engine package.
    $baselineFiles = [
        ...array_map(
            static fn (string $path): string => basename(dirname($path, 3)).'.json',
            (glob(dirname(__DIR__, 2).'/packages/*/resources/contracts/php-api.json') ?: []),
        ),
        ...array_map(static fn (string $package): string => $package.'.json', API_TRANSITION_RETIRED_PACKAGES),
    ];
    sort($baselineFiles);

    expect($map['schema'])->toBe('chatom.api-transition-map/1')
        ->and($map['baseline'])->toBe('1f3dd861695256b3d096b12661f030639df44f3b')
        ->and($map['source']['target_map_sha256'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(array_map(basename(...), $files))->toBe($baselineFiles);

    foreach ($map['types'] as $row) {
        expect($row['phase'])->toBeIn(['P1', 'P2', 'P3', 'P4', 'AI-transcript'])
            ->and($row['basis'])->not->toBe('');
    }

    foreach ($map['surfaces'] as $row) {
        expect($row['verify'])->not->toBe('')->and($row['phase'])->toBeIn(['P1', 'P2', 'P3', 'P4']);
    }
});

it('matches the php-api.json diff from the baseline to the code in both directions', function (): void {
    $baseline = apiTransitionLoad(glob(API_TRANSITION_DIR.'/baseline-1f3dd861/*.json') ?: []);
    $head = apiTransitionHead($this->app, dirname(__DIR__, 2));

    expect(apiTransitionViolations(apiTransitionMap(), $baseline, $head))->toBe([]);
});

it('negative control: an unmapped member, a lost row and a wrong marker each fail', function (): void {
    $baseline = apiTransitionLoad(glob(API_TRANSITION_DIR.'/baseline-1f3dd861/*.json') ?: []);
    $head = apiTransitionHead($this->app, dirname(__DIR__, 2));
    $head['types']['Chatom\Actors\Data\ActorRef']['methods']['sneaky'] = 'sneaky(): void';
    unset($head['types']['Chatom\Storage\Data\FileReference']);
    $head['types']['Chatom\Messages\Data\SearchQuery']['layer'] = 'api';
    $head['platform']['core']['config']['chatom.surprise'] = true;
    $head['platform']['webhooks']['config']['chatom-webhooks.max_redirects'] = 5;
    $head['types']['Chatom\Messages\Contracts\MessageContributor']['methods']['sneaky'] = 'sneaky(): void';
    $map = apiTransitionMap();
    $map['members'] = array_values(array_filter($map['members'], static fn (array $row): bool => $row['member'] !== 'cases.ThreadRoot'));

    expect(apiTransitionViolations($map, $baseline, $head))->toBe([
        'extra added Chatom\Actors\Data\ActorRef methods.sneaky',
        'extra added Chatom\Telemetry\Enums\ProjectionCode cases.ThreadRoot',
        'extra marker Chatom\Messages\Data\SearchQuery: map SpiC, code Api',
        'extra platform added core config:chatom.surprise',
        'extra platform value webhooks config:chatom-webhooks.max_redirects: map 0, code 5',
        'extra surface Chatom\Messages\Contracts\MessageContributor: differs from the pinned candidate (regenerate only with an upgrade-map row)',
        'extra surface Chatom\Messages\Data\SearchQuery: differs from the pinned candidate (regenerate only with an upgrade-map row)',
        'unfulfilled new ∅ -> Chatom\Storage\Data\FileReference: type missing',
    ]);
});

it('requires both approved transcript SPIs and their exact candidate surfaces', function (): void {
    $baseline = apiTransitionLoad(glob(API_TRANSITION_DIR.'/baseline-1f3dd861/*.json') ?: []);
    $head = apiTransitionHead($this->app, dirname(__DIR__, 2));
    $map = apiTransitionMap();
    $rows = array_values(array_filter($map['types'], static fn (array $row): bool => $row['phase'] === 'AI-transcript'));

    expect(array_column($rows, 'target'))->toBe([
        'Chatom\\Documents\\Contracts\\ProjectsPublicNode',
        'Chatom\\Messages\\Contracts\\MessageContentData',
    ]);

    foreach ($rows as $row) {
        expect($row['target_marker'])->toBe($row['target'] === 'Chatom\\Documents\\Contracts\\ProjectsPublicNode' ? 'SpiI' : 'SpiC')
            ->and($row['basis'])->toContain('docs/architecture/durable-delivery-conformance.md');
        $unmapped = $map;
        $unmapped['types'] = array_values(array_filter($map['types'], static fn (array $candidate): bool => $candidate['target'] !== $row['target']));
        expect(apiTransitionViolations($unmapped, $baseline, $head))->toBe(['extra added '.$row['target']]);

        $changed = $head;
        $changed['types'][$row['target']]['methods']['unapproved'] = 'unapproved(): void';
        expect(apiTransitionViolations($map, $baseline, $changed))->toBe([
            'extra surface '.$row['target'].': differs from the pinned candidate (regenerate only with an upgrade-map row)',
        ]);
    }
});

it('requires an explicit amendment and an exact candidate surface for P4 additions', function (): void {
    $baseline = apiTransitionLoad(glob(API_TRANSITION_DIR.'/baseline-1f3dd861/*.json') ?: []);
    $head = apiTransitionHead($this->app, dirname(__DIR__, 2));
    $map = apiTransitionMap();
    $map['types'] = array_values(array_filter($map['types'], static fn (array $row): bool => $row['target'] !== 'Chatom\\Audit\\Contracts\\AuditIds'));

    expect(apiTransitionViolations($map, $baseline, $head))->toBe(['extra added Chatom\\Audit\\Contracts\\AuditIds']);

    $head['types']['Chatom\\Audit\\Contracts\\AuditIds']['methods']['sneaky'] = 'sneaky(): void';
    expect(apiTransitionViolations(apiTransitionMap(), $baseline, $head))->toBe([
        'extra surface Chatom\\Audit\\Contracts\\AuditIds: differs from the pinned candidate (regenerate only with an upgrade-map row)',
    ]);
});

it('requires every P5.2 addition and its exact member or command candidate', function (): void {
    $baseline = apiTransitionLoad(glob(API_TRANSITION_DIR.'/baseline-1f3dd861/*.json') ?: []);
    $head = apiTransitionHead($this->app, dirname(__DIR__, 2));
    $map = apiTransitionMap();
    $members = $commands = 0;

    foreach ($map['members'] as $index => $row) {
        if (! str_starts_with($row['basis'], 'D37 / P5.2')) {
            continue;
        }
        $members++;
        $unmapped = $map;
        unset($unmapped['members'][$index]);
        expect(apiTransitionViolations($unmapped, $baseline, $head))
            ->toBe(["extra added {$row['type']} {$row['member']}"]);

        [$group, $member] = explode('.', $row['member'], 2);
        $changed = $head;
        $changed['types'][$row['type']][$group][$member] = 'unexpected-candidate';
        expect(apiTransitionViolations($map, $baseline, $changed))
            ->toBe(["extra member value {$row['type']} {$row['member']}: differs from the pinned candidate"]);
    }

    foreach ($map['platform'] as $index => $row) {
        if (! str_starts_with($row['basis'], 'D37 / P5.2')) {
            continue;
        }
        $commands++;
        $unmapped = $map;
        unset($unmapped['platform'][$index]);
        expect(apiTransitionViolations($unmapped, $baseline, $head))
            ->toBe(["extra platform {$row['change']} {$row['package']} {$row['key']}"]);

        $changed = $head;
        $name = substr($row['key'], strlen('command:'));

        foreach ($changed['platform'][$row['package']]['commands'] as &$command) {
            if ($command['name'] === $name) {
                $command['signature'] = 'unexpected-candidate';
            }
        }
        unset($command);
        expect(apiTransitionViolations($map, $baseline, $changed))
            ->toBe(["extra platform value {$row['package']} {$row['key']}: map {$row['to']}, code unexpected-candidate"]);
    }

    expect($members)->toBe(4)->and($commands)->toBe(2);
});
