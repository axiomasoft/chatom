<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Arch\Support\ReadBoundary;
use Chatom\Tests\Arch\Support\WriteOwnership;

/**
 * The write-ownership gate (T/A4, boundary-enforcement#architecture-write-gate): owner identity is the Composer
 * package, never a folder; every sink is resolved, a reviewed exact adapter, or frozen starting debt. Fixtures are
 * source probes overlaid on the real tree and never executed.
 */
const WRITE_OWNERSHIP_FIXTURES = __DIR__.'/fixtures/write-ownership';

/** @return array<string, string> */
function writeOwnershipOverlay(string $case): array
{
    return WriteOwnership::overlay(OwnersCatalogue::repository(), WRITE_OWNERSHIP_FIXTURES.'/'.$case);
}

/**
 * The live tree's report (cached: the scan is the expensive part).
 *
 * @return array<string, mixed>
 */
function writeOwnershipLive(): array
{
    static $report = null;

    return $report ??= WriteOwnership::report(OwnersCatalogue::repository());
}

/**
 * A fixture's report: sinks and violations of the overlaid files only.
 *
 * @param  array<string, mixed>|null  $registries
 * @return array{sinks: list<array<string, mixed>>, violations: list<string>}
 */
function writeOwnershipCase(string $case, ?array $registries = null): array
{
    $overlay = writeOwnershipOverlay($case);
    $report = WriteOwnership::report(OwnersCatalogue::repository(), $overlay, $registries);
    $files = array_keys($overlay);

    return [
        'sinks' => array_values(array_filter($report['sinks'], static fn (array $sink): bool => in_array($sink['file'], $files, true))),
        // A violation names the fixture's file or class (registry violations name the method's class).
        'violations' => array_values(array_filter($report['violations'], static function (string $violation) use ($files): bool {
            foreach ($files as $file) {
                if (str_contains($violation, $file) || str_contains($violation, basename($file, '.php'))) {
                    return true;
                }
            }

            return false;
        })),
    ];
}

/** @return list<string> */
function writeOwnershipStatuses(array $case): array
{
    return array_map(static fn (array $sink): string => $sink['status'], $case['sinks']);
}

/**
 * The committed registries with a mutation applied to one of them.
 *
 * @return array{seams: list<array<string, mixed>>, adapters: list<array<string, mixed>>, legacy: list<array<string, mixed>>}
 */
function writeOwnershipRegistries(?Closure $mutate = null): array
{
    $registries = WriteOwnership::registries();

    return $mutate === null ? $registries : $mutate($registries);
}

it('passes the live tree with only the frozen starting debt reported as migration_pending', function (): void {
    $report = writeOwnershipLive();
    $statuses = array_count_values(array_map(static fn (array $sink): string => $sink['status'], $report['sinks']));

    expect($report['violations'])->toBe([])
        ->and($statuses['migration_pending'] ?? 0)->toBe(count(WriteOwnership::registries()['seams']))
        ->and($statuses)->not->toHaveKey('unresolved')
        ->and($statuses)->not->toHaveKey('foreign')
        ->and($statuses['own'] ?? 0)->toBeGreaterThan(100)
        ->and($report['pending'])->toHaveCount(count(WriteOwnership::registries()['seams']));
});

it('keeps every unresolved or debt sink in the report with its reason', function (): void {
    $kept = array_filter(writeOwnershipLive()['sinks'], static fn (array $sink): bool => $sink['status'] !== 'own');

    expect($kept)->not->toBeEmpty();

    foreach ($kept as $sink) {
        expect($sink['file'])->toStartWith('packages/')
            ->and($sink['line'])->toBeGreaterThan(0)
            ->and($sink['caller'])->toContain('::')
            ->and($sink['status'])->toBeIn(['migration_pending', 'adapter', 'host-adapter'])
            ->and($sink['reason'] ?? $sink['target_owner'])->not->toBeNull();
    }
});

it('has zero firstparty migration debt after owner-state migration', function (): void {
    $proofObservations = [];
    expect(WriteOwnership::registries()['seams'])->toBe([])
        ->and(writeOwnershipLive()['pending'])->toBe([])
        ->and(ConformanceProofControl::observeFindings(WriteOwnership::strictViolations(writeOwnershipLive()), $proofObservations, 'attempt-1'))->toBe([]);
    ConformanceProofControl::verifyFindings('tests/Arch/WriteOwnershipTest.php::has zero firstparty migration debt after owner-state migration', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('accepts a feature writing its own tables whatever the folder is called', function (): void {
    $case = writeOwnershipCase('legal-own');

    expect($case['violations'])->toBe([])
        ->and($case['sinks'])->toHaveCount(6)
        ->and(array_unique(writeOwnershipStatuses($case)))->toBe(['own']);
});

it('accepts a call to a classified owner port: the SQL belongs to the owner adapter', function (): void {
    $case = writeOwnershipCase('legal-owner-port');

    expect($case['violations'])->toBe([])->and($case['sinks'])->toBe([]);
});

it('rejects the audited feature to core UPDATE inside Persistence with owner, file and line', function (): void {
    $case = writeOwnershipCase('foreign-core');

    expect($case['sinks'])->toHaveCount(1)
        ->and($case['sinks'][0])->toMatchArray(['package' => 'forum', 'target_owner' => 'core', 'family' => 'query-update', 'status' => 'foreign'])
        ->and($case['violations'])->toHaveCount(1)
        ->and($case['violations'][0])->toMatch('~ForeignCoreUpdate\.php:\d+ .*ForeignCoreUpdate::run: query-update writes physical:chatom_messages owned by core, not by forum~');
});

it('rejects core writing a feature table and a feature writing a sibling table', function (): void {
    $core = writeOwnershipCase('foreign-feature');
    $sibling = writeOwnershipCase('foreign-sibling');

    expect(array_column($core['sinks'], 'target_owner'))->toBe(['forum', 'poll'])
        ->and(writeOwnershipStatuses($core))->toBe(['foreign', 'foreign'])
        ->and($core['violations'])->toHaveCount(2)
        ->and(array_column($sibling['sinks'], 'target_owner'))->toBe(['forum', 'forum'])
        ->and($sibling['violations'])->toHaveCount(2)
        ->and($sibling['violations'][0])->toContain('not by poll');
});

it('rejects a foreign write through an aliased facade, a typed connection and a local builder', function (): void {
    $case = writeOwnershipCase('aliased-facade');

    expect(array_column($case['sinks'], 'family'))->toBe(['query-delete', 'query-upsert', 'query-insert'])
        ->and(array_column($case['sinks'], 'target'))->toBe(['physical:chatom_channels', 'physical:chatom_members', 'physical:chatom_pins'])
        ->and($case['violations'])->toHaveCount(3);
});

it('rejects a foreign model save even inside Persistence, through a host-bound subclass and a static call', function (): void {
    $case = writeOwnershipCase('model-save');

    expect(array_column($case['sinks'], 'family'))->toBe(['model-save', 'model-save', 'query-update', 'model-create'])
        ->and(array_unique(array_column($case['sinks'], 'target_owner')))->toBe(['core'])
        ->and($case['violations'])->toHaveCount(4);
});

it('resolves a space-resolved logical name to its component and keeps an own table legal', function (): void {
    $case = writeOwnershipCase('dynamic-space-table');

    expect(array_column($case['sinks'], 'target'))->toBe(['logical:messages', 'logical:messages', 'logical:topics'])
        ->and(writeOwnershipStatuses($case))->toBe(['foreign', 'foreign', 'own'])
        ->and($case['violations'])->toHaveCount(2);
});

it('rejects an unknown dynamic target without an exact adapter and keeps it in the report', function (): void {
    $case = writeOwnershipCase('unresolved-target');

    expect(writeOwnershipStatuses($case))->toBe(['unresolved', 'unresolved', 'unresolved'])
        ->and(array_column($case['sinks'], 'family'))->toBe(['query-update', 'raw-sql', 'raw-sql'])
        ->and($case['violations'])->toHaveCount(3)
        ->and($case['violations'][0])->toContain('target is unresolved');
});

it('rejects schema create, alter, drop and rename of a table another package owns', function (): void {
    $case = writeOwnershipCase('foreign-ddl');

    expect(array_column($case['sinks'], 'family'))->toBe(['schema-alter', 'schema-drop', 'schema-rename', 'schema-create'])
        ->and(writeOwnershipStatuses($case))->toBe(['foreign', 'foreign', 'foreign', 'own'])
        ->and($case['violations'])->toHaveCount(3);
});

it('never lets an annotation authorize a write by itself', function (): void {
    $case = writeOwnershipCase('annotation-forgery');
    $violations = implode("\n", $case['violations']);

    expect($case['violations'])->not->toBeEmpty()
        ->and($violations)->toContain('@chatom-write-owner forum has no exact write-adapters.json row')
        ->and($violations)->toContain('AnnotationForgery::annotatedButForeign: query-insert writes physical:chatom_messages owned by core')
        ->and($violations)->toContain('AnnotationForgery::unregistered: query-insert target is unresolved');
});

it('rejects a stale adapter row, a changed method digest and a widened component set', function (): void {
    $stale = writeOwnershipRegistries(static function (array $registries): array {
        $registries['adapters'][0]['method_ast_digest'] = str_repeat('0', 40);

        return $registries;
    });
    $widened = writeOwnershipRegistries(static function (array $registries): array {
        $registries['adapters'][1]['components'][] = 'invented';

        return $registries;
    });
    $unguarded = writeOwnershipRegistries(static function (array $registries): array {
        $registries['adapters'][2]['guard_method_ast_digest'] = str_repeat('1', 40);

        return $registries;
    });

    $report = WriteOwnership::report(OwnersCatalogue::repository(), [], $stale);
    $violations = implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $widened)['violations']);
    $guard = implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $unguarded)['violations']);

    expect(implode("\n", $report['violations']))->toContain('stale entry or changed method digest')
        ->and(implode("\n", $report['violations']))->toContain('LiveSchemaWriter::create: schema-create target is unresolved')
        ->and($violations)->toContain('components must be declared schema components')
        ->and($guard)->toContain('guard_method is missing or its digest changed');
});

// Synthetic debt controls remain executable after the production inventory reaches zero.
function writeOwnershipSynthetic(): array
{
    $overlay = writeOwnershipOverlay('unresolved-target');
    $scan = WriteOwnership::report(OwnersCatalogue::repository(), $overlay);
    $sink = array_values(array_filter($scan['sinks'], static fn (array $sink): bool => in_array($sink['file'], array_keys($overlay), true)))[0];
    $registry = writeOwnershipRegistries();
    $registry['seams'][] = ['caller' => $sink['caller'], 'package' => $sink['package'], 'target_owner' => 'core',
        'sink_family' => $sink['family'], 'sink_ast_digest' => $sink['digest'], 'regression_test' => 'tests/Arch/WriteOwnershipTest.php'];

    return [$overlay, $registry, $sink];
}

it('keeps synthetic frozen debt observable and rejects strict qualification while any row remains', function (): void {
    [$overlay, $registry] = writeOwnershipSynthetic();
    $report = WriteOwnership::report(OwnersCatalogue::repository(), $overlay, $registry);
    expect($report['pending'])->not->toBe([])
        ->and(implode("\n", WriteOwnership::strictViolations($report, $registry)))->toContain('write-seams.json is not empty')->toContain('migration_pending sink')
        ->and(WriteOwnership::strictViolations(writeOwnershipLive()))->toBe([]);
});

it('rejects forged omitted retargeted and stale synthetic debt rows', function (): void {
    [$overlay, $registry] = writeOwnershipSynthetic();
    $forged = $registry;
    $forged['seams'][0]['sink_ast_digest'] = str_repeat('0', 40);
    $stale = $registry;
    $stale['seams'][0]['caller'] = 'Chatom\Gone\Class::method';
    $owner = $registry;
    $owner['seams'][0]['target_owner'] = 'missing-owner';
    foreach ([$forged, $stale] as $invalid) {
        expect(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), $overlay, $invalid)['violations']))->toContain('stale row')->toContain('target is unresolved');
    }
    expect(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), $overlay, $owner)['violations']))->toContain('target_owner must be another first-party package')
        ->and(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), $overlay)['violations']))->toContain('target is unresolved');
});

it('preserves exact guarded host SQL operations and rejects missing guard stale digest and widened operations', function (): void {
    $registry = writeOwnershipRegistries();
    expect(WriteOwnership::report(OwnersCatalogue::repository(), [], $registry)['violations'])->toBe([]);
    $path = 'packages/core/src/Documents/Internal/Compatibility/LegacyHostNodeStateAdapter.php';
    $source = (string) file_get_contents(OwnersCatalogue::repository()->root.'/'.$path);
    $changed = str_replace('$'.'this->guard($'.'definition, $'."space, 'LEGACY_HOST_NODE_REQUIRED')", "(new \\Illuminate\\Database\\Eloquent\\Model)->setAttribute('guard', 'LEGACY_HOST_NODE_REQUIRED')", $source);
    expect($changed)->not->toBe($source);
    $mutated = WriteOwnership::reads(OwnersCatalogue::repository(), [$path => $changed]);
    $rehashed = $registry;
    foreach ($rehashed['legacy'] as &$row) {
        $row['structural_digest'] = $mutated['methods'][$row['method']];
    }
    unset($row);
    // Matching digest and diagnostic cannot replace the actual guard before SQL.
    $report = WriteOwnership::report(OwnersCatalogue::repository(), [$path => $changed], $rehashed);
    expect(implode("\n", $report['violations']))->toContain('missing guard');
    $stale = $registry;
    $stale['legacy'][2]['structural_digest'] = str_repeat('0', 40);
    expect(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $stale)['violations']))->toContain('changed structural/guard digest');
    $widened = $registry;
    $widened['legacy'][2]['operations'][] = 'raw-sql';
    expect(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $widened)['violations']))->toContain('unmodeled host operations');
});

it('does not launder firstparty migration debt into permanent compatibility', function (): void {
    [$overlay, $registry, $sink] = writeOwnershipSynthetic();
    $scan = WriteOwnership::report(OwnersCatalogue::repository(), $overlay);
    $registry['legacy'][] = ['method' => $sink['caller'], 'operations' => [$sink['family']], 'guard' => 'EXTERNAL_HOST_REQUIRED',
        'host_owner' => 'poll', 'test' => 'tests/Arch/WriteOwnershipTest.php', 'structural_digest' => $scan['methods'][$sink['caller']]];
    $violations = implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), $overlay, $registry)['violations']);
    expect($violations)->toContain('only the exact legacy host adapter classes')->toContain('first-party owner cannot')->toContain('cannot be reclassified');
});

it('rejects firstparty SQL inside a real guarded host method even with refreshed digests', function (): void {
    $path = 'packages/core/src/Documents/Internal/Compatibility/LegacyHostNodeStateAdapter.php';
    $source = (string) file_get_contents(OwnersCatalogue::repository()->root.'/'.$path);
    $changed = str_replace('return array_values($'.'model->newQuery()->whereIn', "\\Illuminate\\Support\\Facades\\DB::table('chatom_messages')->update(['body' => 'forged']);\n        \\Illuminate\\Support\\Facades\\DB::table('chatom_messages')->get();\n        return array_values($".'model->newQuery()->whereIn', $source);
    expect($changed)->not->toBe($source);
    $overlay = [$path => $changed];
    $scan = WriteOwnership::reads(OwnersCatalogue::repository(), $overlay);
    $write = writeOwnershipRegistries();
    foreach ($write['legacy'] as &$row) {
        $row['structural_digest'] = $scan['methods'][$row['method']];
    }
    unset($row);
    $read = ReadBoundary::registries();
    $read['legacy'] = $write['legacy'];

    expect(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), $overlay, $write)['violations']))->toContain('legacy host bridge cannot write a first-party target')
        ->and(implode("\n", ReadBoundary::report(OwnersCatalogue::repository(), $overlay, $read)['violations']))->toContain('LegacyHostNodeStateAdapter::loadRows: table → physical:chatom_messages');
});

it('resolves the write owner after a connection query or a replaced FROM target', function (): void {
    $case = writeOwnershipCase('query-from');

    expect($case['sinks'])->toHaveCount(2)
        ->and(array_column($case['sinks'], 'target_owner'))->toBe(['core', 'core'])
        ->and(array_unique(writeOwnershipStatuses($case)))->toBe(['foreign'])
        ->and($case['violations'])->toHaveCount(2);
});

it('fails closed when any table helper return can name another owner', function (): void {
    $case = writeOwnershipCase('helper-alternatives');

    expect($case['sinks'])->toHaveCount(1)
        ->and(writeOwnershipStatuses($case))->toBe(['unresolved'])
        ->and($case['violations'])->toHaveCount(1);
});
