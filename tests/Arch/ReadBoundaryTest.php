<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Arch\Support\ReadBoundary;
use Chatom\Tests\Arch\Support\WriteOwnership;

/**
 * The read-boundary gate (T/A5, boundary-enforcement#read-boundary-gate): the single detector for foreign ORM and
 * raw-table reads. Fixtures are source probes overlaid on the real tree and never executed; the committed
 * read-seams.json is the frozen starting debt, derivable from the scan.
 */
const READ_BOUNDARY_FIXTURES = __DIR__.'/fixtures/read-boundary';

/** @return array<string, string> */
function readBoundaryOverlay(string $case): array
{
    return WriteOwnership::overlay(OwnersCatalogue::repository(), READ_BOUNDARY_FIXTURES.'/'.$case);
}

/** @return array<string, mixed> */
function readBoundaryLive(): array
{
    static $report = null;

    return $report ??= ReadBoundary::report(OwnersCatalogue::repository());
}

/**
 * One fixture's crossings and violations (the committed registries unless replaced).
 *
 * @param  array<string, mixed>|null  $registries
 * @return array{reads: list<array<string, mixed>>, violations: list<string>}
 */
function readBoundaryCase(string $case, ?array $registries = null): array
{
    $overlay = readBoundaryOverlay($case);
    $report = ReadBoundary::report(OwnersCatalogue::repository(), $overlay, $registries);
    $files = array_keys($overlay);
    $names = array_map(static fn (string $file): string => basename($file, '.php'), $files);

    return [
        'reads' => array_values(array_filter($report['reads'], static fn (array $read): bool => in_array($read['file'], $files, true))),
        'violations' => array_values(array_filter($report['violations'], static function (string $violation) use ($names): bool {
            foreach ($names as $name) {
                if (str_contains($violation, $name)) {
                    return true;
                }
            }

            return false;
        })),
    ];
}

/**
 * The committed registries, optionally changed.
 *
 * @return array{seams: list<array<string, mixed>>, adapters: list<array<string, mixed>>, legacy: list<array<string, mixed>>, bindings: list<array<string, mixed>>}
 */
function readBoundaryRegistries(?Closure $change = null): array
{
    $registries = ReadBoundary::registries();

    return $change === null ? $registries : $change($registries);
}

/** @return list<string> */
function readBoundaryKinds(array $case): array
{
    return array_map(static fn (array $read): string => $read['kind'], $case['reads']);
}

it('passes the live tree with only the frozen starting crossings reported as migration_pending', function (): void {
    $report = readBoundaryLive();
    $statuses = array_count_values(array_map(static fn (array $read): string => $read['status'] ?? '', $report['reads']));

    expect($report['violations'])->toBe([])
        ->and($statuses['migration_pending'])->toBe(count(ReadBoundary::registries()['seams']))
        ->and($statuses)->not->toHaveKey('violation')
        ->and($report['pending'])->toHaveCount(count(ReadBoundary::registries()['seams']));
});

it('derives the committed read-seams.json exactly from the scan: no hand-counted allowance', function (): void {
    $baseline = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/Ownership/read-seams.json'), true, flags: JSON_THROW_ON_ERROR);
    $derived = ReadBoundary::inventory(readBoundaryLive(), $baseline['baseline_head']);
    $strip = static fn (array $row): array => array_diff_key($row, ['line' => true, 'file' => true]);

    expect(array_map($strip, $derived))->toBe(array_map($strip, $baseline['seams']))
        ->and(array_values(array_unique(array_column($baseline['seams'], 'migration_item'))))->toEqualCanonicalizing(['P2.3', 'P2.5'])
        ->and(array_values(array_unique(array_column($baseline['seams'], 'package'))))->toContain('forum', 'core', 'poll', 'attachments', 'webhooks');
});

it('keeps the Forum ranking, search and read-state raw table reads in the inventory', function (): void {
    $tables = array_filter(readBoundaryLive()['reads'], static fn (array $read): bool => $read['kind'] === 'table' && $read['package'] === 'forum');
    $files = array_unique(array_column($tables, 'file'));
    sort($files);

    expect($files)->toContain(
        'packages/forum/src/Ranking/Internal/Persistence/ForumRankingReadRepository.php',
        'packages/forum/src/ReadState/Internal/Persistence/ForumReadStateReadRepository.php',
    );
});

it('keeps the host model definitions as a closed, restricted-shape list', function (): void {
    $bindings = readBoundaryLive()['bindings'];

    expect(array_column($bindings, 'class'))->toContain('Chatom\Forum\Internal\Models\ForumMessage', 'Chatom\Forum\Internal\Models\ForumChannel')
        ->and(array_unique(array_column($bindings, 'entity_owner')))->toBe(['core']);
});

it('identifies a foreign model returned natively and inside a generic paginator', function (): void {
    $case = readBoundaryCase('foreign-model-return');

    expect(readBoundaryKinds($case))->toBe(['signature', 'signature'])
        ->and(array_column($case['reads'], 'slot'))->toBe(['return', 'return'])
        ->and($case['violations'])->toHaveCount(2)
        ->and($case['violations'][0])->toMatch('~PostsProbe\.php:\d+ .*PostsProbe::latest: signature → Chatom\\\\Messages\\\\Models\\\\Message \(owner core\)~');
});

it('identifies a foreign model in a builder parameter even when the native type is a union', function (): void {
    $case = readBoundaryCase('foreign-builder-argument');

    expect(array_column($case['reads'], 'target'))->toBe(['Chatom\Members\Models\ChannelMember'])
        ->and(array_column($case['reads'], 'slot'))->toBe(['$scope'])
        ->and($case['violations'])->toHaveCount(1);
});

it('rejects an aliased foreign model in a generic and a class-string path', function (): void {
    $case = readBoundaryCase('generic-paginator');

    expect(array_column($case['reads'], 'target'))->toBe(['Chatom\Messages\Models\Message', 'Chatom\Messages\Models\Message'])
        ->and(array_column($case['reads'], 'slot'))->toBe(['var', 'return'])
        ->and($case['violations'])->toHaveCount(2);
});

it('rejects a lazy relation traversal on a foreign model', function (): void {
    $case = readBoundaryCase('lazy-relation');

    expect(readBoundaryKinds($case))->toBe(['signature', 'lazy-relation'])
        ->and($case['reads'][1]['members'])->toBe(['channel'])
        ->and($case['violations'])->toHaveCount(2);
});

it('rejects queries started on a foreign model, statically and through an instance', function (): void {
    $case = readBoundaryCase('model-query');

    expect(readBoundaryKinds($case))->toBe(['model-query', 'model-query'])
        ->and(array_column($case['reads'], 'target'))->toBe(['logical:messages', 'logical:channels'])
        ->and($case['violations'])->toHaveCount(2);
});

it('permits an own repository model, an immutable core view and a page of views', function (): void {
    $own = readBoundaryCase('allowed-own-model');
    $view = readBoundaryCase('allowed-core-view');

    expect($own['reads'])->toBe([])->and($own['violations'])->toBe([])
        ->and($view['reads'])->toBe([])->and($view['violations'])->toBe([]);
});

it('permits a host model definition with only the approved space-binding hooks, listed exactly', function (): void {
    $listed = readBoundaryRegistries(static function (array $registries): array {
        $registries['bindings'][] = ['class' => 'Chatom\Forum\Internal\Models\BoundNote', 'extends' => 'Chatom\Messages\Models\Message', 'package' => 'forum', 'entity_owner' => 'core'];

        return $registries;
    });

    $allowed = readBoundaryCase('allowed-host-binding', $listed);
    $unlisted = readBoundaryCase('allowed-host-binding');

    expect($allowed['violations'])->toBe([])
        ->and($allowed['reads'])->toBe([])
        ->and(implode("\n", $unlisted['violations']))->toContain('type-bindings.json lacks the host model definition Chatom\Forum\Internal\Models\BoundNote');
});

it('rejects a "binding" that holds a foreign query', function (): void {
    $case = readBoundaryCase('forbidden-host-binding');
    $violations = implode("\n", $case['violations']);

    expect($violations)->toContain('holds more than space-binding hooks (method recent)')
        ->and($violations)->toContain('QueryingBoundNote::recent: model-query → logical:messages (owner core)');
});

/** @return array<string, mixed> */
function readBoundaryPipelineRow(array $read, string $phase = 'pipeline'): array
{
    return [
        'caller' => $read['caller'], 'package' => $read['package'], 'file' => $read['file'], 'line' => $read['line'], 'kind' => $read['kind'], 'target' => $read['target'],
        'target_owner' => $read['target_owner'], 'slot' => $read['slot'] ?? '', 'ordinal' => 0, 'members' => $read['members'], 'phase' => $phase, 'migration_item' => 'P2.3',
        'regression_test' => 'tests/Arch/ReadBoundaryTest.php',
    ];
}

it('permits the exact remaining pipeline attribute read and rejects a query or write in the same class', function (): void {
    $fact = readBoundaryCase('allowed-pipeline-attribute')['reads'][0];
    $row = readBoundaryPipelineRow($fact);
    $registries = readBoundaryRegistries(static function (array $registries) use ($row): array {
        $registries['seams'][] = $row;

        return $registries;
    });

    $allowed = readBoundaryCase('allowed-pipeline-attribute', $registries);

    // The same fact now queries and writes: its member set differs from the recorded row.
    $mutated = readBoundaryOverlay('forbidden-pipeline-write');
    $forbidden = ReadBoundary::report(OwnersCatalogue::repository(), $mutated, $registries);
    $forbiddenViolations = implode("\n", array_filter($forbidden['violations'], static fn (string $violation): bool => str_contains($violation, 'QueryingFact')));

    // And a row that records a query/write member is itself refused for a pipeline fact.
    $recorded = readBoundaryCase('forbidden-pipeline-write')['reads'][0];
    $recordedRow = readBoundaryPipelineRow($recorded);
    $wrong = readBoundaryRegistries(static function (array $registries) use ($recordedRow): array {
        $registries['seams'][] = $recordedRow;

        return $registries;
    });

    expect($allowed['violations'])->toBe([])
        ->and($allowed['reads'][0]['status'])->toBe('migration_pending')
        ->and($forbiddenViolations)->toContain('QueryingFact::touchIt: signature → Chatom\Messages\Models\Message')
        ->and(implode("\n", readBoundaryCase('forbidden-pipeline-write', $wrong)['violations']))->toContain('a pipeline fact permits recorded attribute reads only');
});

it('rejects a raw foreign table read, join, sub-select, aliased resolver and shared lock', function (): void {
    $cases = [
        'foreign-core-table-select' => ['table', 'physical:chatom_messages'],
        'foreign-core-join' => ['table', 'physical:chatom_channels'],
        'aliased-table-resolver' => ['table', 'logical:messages'],
        'foreign-shared-lock' => ['table', 'physical:chatom_channels'],
    ];

    foreach ($cases as $case => [$kind, $target]) {
        $result = readBoundaryCase($case);

        expect(readBoundaryKinds($result))->toBe([$kind], $case)
            ->and(array_column($result['reads'], 'target'))->toBe([$target], $case)
            ->and($result['violations'])->toHaveCount(1, $case);
    }

    $sub = readBoundaryCase('raw-core-subquery');

    expect(readBoundaryKinds($sub))->toBe(['table', 'raw-table'])
        ->and(array_column($sub['reads'], 'target'))->toBe(['physical:chatom_members', 'physical:chatom_messages'])
        ->and($sub['violations'])->toHaveCount(2);
});

it('fails a dynamic table name with a diagnostic requiring an explicit typed owner adapter', function (): void {
    $case = readBoundaryCase('dynamic-core-table-name');

    expect($case['reads'][0]['status'])->toBe('violation')
        ->and($case['violations'][0])->toContain('dynamic table name')
        ->and($case['violations'][0])->toContain('use an explicit typed owner adapter');
});

it('permits an aggregate over an own table and a caller-owned builder in an owner listing seam', function (): void {
    expect(readBoundaryCase('own-table-aggregate')['reads'])->toBe([])
        ->and(readBoundaryCase('own-table-aggregate')['violations'])->toBe([])
        ->and(readBoundaryCase('owner-listing-adapter')['reads'])->toBe([])
        ->and(readBoundaryCase('owner-listing-adapter')['violations'])->toBe([]);
});

it('permits only the exact registered owner aggregate seam, pinned by its method digest', function (): void {
    $overlay = readBoundaryOverlay('owner-aggregate-adapter');
    $class = 'Chatom\Messages\Internal\StreamAggregateProbe';
    $digest = WriteOwnership::reads(OwnersCatalogue::repository(), $overlay)['methods'][$class.'::sumOwnedMetric'] ?? null;
    $adapter = [
        'method' => $class.'::sumOwnedMetric', 'kinds' => ['table'], 'targets' => ['physical:chatom_forum_message_vote_stats'],
        'reason' => 'bounded aggregate over the feature metric table', 'test' => 'tests/Arch/ReadBoundaryTest.php', 'method_ast_digest' => $digest,
    ];
    $registered = readBoundaryRegistries(static function (array $registries) use ($adapter): array {
        $registries['adapters'][] = $adapter;

        return $registries;
    });
    $tampered = readBoundaryRegistries(static function (array $registries) use ($adapter): array {
        $registries['adapters'][] = [...$adapter, 'method_ast_digest' => str_repeat('0', 40)];

        return $registries;
    });

    $case = readBoundaryCase('owner-aggregate-adapter', $registered);
    $statuses = array_column($case['reads'], 'status', 'caller');

    expect($digest)->not->toBeNull()
        ->and($statuses[$class.'::sumOwnedMetric'])->toBe('adapter')
        ->and($statuses[$class.'::unlisted'])->toBe('violation')
        ->and($case['violations'])->toHaveCount(1)
        ->and(implode("\n", readBoundaryCase('owner-aggregate-adapter', $tampered)['violations']))->toContain('stale entry or changed method digest');
});

it('lets a guarded legacy host method read an unresolved target but never a core table', function (): void {
    $unresolved = readBoundaryOverlay('dynamic-core-table-name');
    $core = readBoundaryOverlay('foreign-core-table-select');
    $dynamic = 'Chatom\Forum\Internal\Persistence\DynamicTable::read';
    $coreCaller = 'Chatom\Forum\Internal\Persistence\TableSelect::ids';
    $digests = [
        ...WriteOwnership::reads(OwnersCatalogue::repository(), $unresolved)['methods'],
        ...WriteOwnership::reads(OwnersCatalogue::repository(), $core)['methods'],
    ];
    $row = static fn (string $method): array => ['method' => $method, 'operations' => ['read-table'], 'guard' => 'EXTERNAL_HOST_REQUIRED', 'test' => 'tests/Arch/ReadBoundaryTest.php', 'host_owner' => 'acme', 'structural_digest' => $digests[$method]];
    $registries = readBoundaryRegistries(static function (array $registries) use ($row, $dynamic, $coreCaller): array {
        $registries['legacy'][] = $row($dynamic);
        $registries['legacy'][] = $row($coreCaller);

        return $registries;
    });

    $dynamicCase = readBoundaryCase('dynamic-core-table-name', $registries);
    $coreCase = readBoundaryCase('foreign-core-table-select', $registries);

    expect($dynamicCase['reads'][0]['status'])->toBe('host-adapter')
        ->and($coreCase['reads'][0]['status'])->toBe('violation')
        ->and(implode("\n", $coreCase['violations']))->toContain('TableSelect::ids: table → physical:chatom_messages (owner core) is not a classified port')
        ->and(implode("\n", $coreCase['violations']))->toContain('stale read entry or changed method digest');
});

// --- staged migration debt ----------------------------------------------------------------------------------

it('rejects growth: an added crossing next to the frozen debt', function (): void {
    $path = 'packages/forum/src/Internal/Services/ForumActorGuard.php';
    $source = (string) file_get_contents(OwnersCatalogue::repository()->root.'/'.$path);
    $grown = preg_replace('/(\n\s+public function assertInChannel\()/', "\n    public function extraRead(): mixed\n    {\n        return \\Chatom\\Messages\\Models\\Message::query()->first();\n    }\n$1", $source, 1);
    expect($grown)->not->toBe($source);

    $report = ReadBoundary::report(OwnersCatalogue::repository(), [$path => $grown]);

    expect(implode("\n", $report['violations']))->toContain('ForumActorGuard::extraRead: model-query → logical:messages');
});

it('rejects a stale or widened inventory row and an omitted one', function (): void {
    $stale = readBoundaryRegistries(static function (array $registries): array {
        $registries['seams'][] = [...$registries['seams'][0], 'caller' => 'Chatom\Gone\Class::method'];

        return $registries;
    });
    $widened = readBoundaryRegistries(static function (array $registries): array {
        $registries['seams'][0]['members'][] = 'save()';

        return $registries;
    });
    $omitted = readBoundaryRegistries(static function (array $registries): array {
        array_shift($registries['seams']);

        return $registries;
    });

    expect(implode("\n", ReadBoundary::report(OwnersCatalogue::repository(), [], $stale)['violations']))->toContain('Chatom\Gone\Class::method')->toContain('stale row')
        ->and(implode("\n", ReadBoundary::report(OwnersCatalogue::repository(), [], $widened)['violations']))->toContain('stale row')->toContain('is not a classified port or registered crossing')
        ->and(implode("\n", ReadBoundary::report(OwnersCatalogue::repository(), [], $omitted)['violations']))->toContain('is not a classified port or registered crossing')
        ->and(implode("\n", ReadBoundary::report(OwnersCatalogue::repository(), [], $omitted)['violations']))->not->toContain('stale row');
});

it('refuses to reclassify first-party read debt as host compatibility', function (): void {
    $live = readBoundaryLive();
    $seam = ReadBoundary::registries()['seams'][0];
    $digest = WriteOwnership::reads(OwnersCatalogue::repository())['methods'][$seam['caller']] ?? null;
    $laundered = readBoundaryRegistries(static function (array $registries) use ($seam, $digest): array {
        $registries['legacy'][] = ['method' => $seam['caller'], 'operations' => ['read-'.$seam['kind']], 'guard' => 'X', 'test' => 'tests/Arch/ReadBoundaryTest.php', 'host_owner' => 'acme', 'structural_digest' => $digest];

        return $registries;
    });

    expect($live['violations'])->toBe([])
        ->and(implode("\n", ReadBoundary::report(OwnersCatalogue::repository(), [], $laundered)['violations']))->toContain('first-party read debt and cannot be reclassified as host compatibility');
});

it('refuses nonempty read debt in strict qualification and closure', function (): void {
    $strict = ReadBoundary::strictViolations(readBoundaryLive());
    $empty = ['seams' => [], 'adapters' => [], 'legacy' => [], 'bindings' => ReadBoundary::registries()['bindings']];

    expect(implode("\n", $strict))->toContain('read-seams.json is not empty')->toContain('migration_pending crossing')
        ->and(ReadBoundary::strictViolations(['reads' => [], 'violations' => [], 'pending' => [], 'bindings' => []], $empty))->toBe([]);
});

it('shares the guarded legacy host registry with the write gate', function (): void {
    $registries = ReadBoundary::registries();
    $writes = WriteOwnership::registries();

    expect($registries['legacy'])->toBe($writes['legacy']);
});
