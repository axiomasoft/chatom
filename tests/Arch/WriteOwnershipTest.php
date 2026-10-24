<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\OwnersCatalogue;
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

it('records the frozen core and Poll child-state debt by caller, family and sink digest', function (): void {
    $pending = array_values(array_filter(writeOwnershipLive()['sinks'], static fn (array $sink): bool => $sink['status'] === 'migration_pending'));
    $callers = array_map(static fn (array $sink): string => $sink['caller'].' '.$sink['family'], $pending);
    sort($callers);

    expect($callers)->toBe([
        'Chatom\Documents\Internal\Services\ExtensionChildWriter::reconcile query-delete',
        'Chatom\Documents\Internal\Services\ExtensionChildWriter::writeRow model-create',
        'Chatom\Documents\Internal\Services\ExtensionChildWriter::writeRow model-save',
        'Chatom\Poll\Internal\Handlers\PollHandler::close model-save',
        'Chatom\Poll\Internal\Handlers\PollHandler::refreshAggregate model-save',
    ]);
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

// --- staged migration debt (EX1) ------------------------------------------------------------------------------

it('rejects an added sink even next to the frozen debt', function (): void {
    $path = 'packages/core/src/Documents/Internal/Services/ExtensionChildWriter.php';
    $source = (string) file_get_contents(OwnersCatalogue::repository()->root.'/'.$path);
    $added = str_replace('        $query->delete();', "        \$query->delete();\n        \$query->forceDelete();", $source);
    expect($added)->not->toBe($source);

    $report = WriteOwnership::report(OwnersCatalogue::repository(), [$path => $added]);

    expect(implode("\n", $report['violations']))->toContain('ExtensionChildWriter::reconcile: query-delete target is unresolved');
});

it('rejects a changed sink AST: the debt row is stale and the sink is unauthorized', function (): void {
    $path = 'packages/core/src/Documents/Internal/Services/ExtensionChildWriter.php';
    $source = (string) file_get_contents(OwnersCatalogue::repository()->root.'/'.$path);
    $changed = str_replace('$existing->forceFill($metadata)->save();', '$existing->forceFill([...$metadata, \'extra\' => 1])->save();', $source);
    expect($changed)->not->toBe($source);

    $violations = implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [$path => $changed])['violations']);

    expect($violations)->toContain('ExtensionChildWriter::writeRow: model-save target is unresolved')
        ->and($violations)->toContain('ExtensionChildWriter::writeRow (model-save): stale row');
});

it('lets an unchanged sink survive an edit of the surrounding non-write code', function (): void {
    $path = 'packages/core/src/Documents/Internal/Services/ExtensionChildWriter.php';
    $source = (string) file_get_contents(OwnersCatalogue::repository()->root.'/'.$path);
    $edited = str_replace('public function reconcile(', "// a comment and a blank line moved the sink\n\n    public function reconcile(", $source);
    expect($edited)->not->toBe($source);

    $report = WriteOwnership::report(OwnersCatalogue::repository(), [$path => $edited]);

    expect($report['violations'])->toBe([])->and($report['pending'])->toHaveCount(count(WriteOwnership::registries()['seams']));
});

it('rejects a forged digest and an omitted entry', function (): void {
    $forged = writeOwnershipRegistries(static function (array $registries): array {
        $registries['seams'][0]['sink_ast_digest'] = str_repeat('a', 40);

        return $registries;
    });
    $omitted = writeOwnershipRegistries(static function (array $registries): array {
        array_shift($registries['seams']);

        return $registries;
    });

    $forgedViolations = implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $forged)['violations']);
    $omittedViolations = implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $omitted)['violations']);

    expect($forgedViolations)->toContain('stale row')->and($forgedViolations)->toContain('target is unresolved')
        ->and($omittedViolations)->toContain('target is unresolved (')
        ->and($omittedViolations)->not->toContain('stale row');
});

it('refuses a new target owner, a new sink family and a stale debt row', function (): void {
    $retargeted = writeOwnershipRegistries(static function (array $registries): array {
        $registries['seams'][0]['package'] = 'forum';

        return $registries;
    });
    $unowned = writeOwnershipRegistries(static function (array $registries): array {
        $registries['seams'][0]['target_owner'] = 'core';

        return $registries;
    });
    $extra = writeOwnershipRegistries(static function (array $registries): array {
        $registries['seams'][] = [...$registries['seams'][0], 'caller' => 'Chatom\\Gone\\Class::method'];

        return $registries;
    });

    expect(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $retargeted)['violations']))->toContain('stale row')
        ->and(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $unowned)['violations']))->toContain('target_owner must be another first-party package')
        ->and(implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $extra)['violations']))->toContain('Chatom\Gone\Class::method (model-save): stale row');
});

it('refuses to reclassify first-party debt as host compatibility', function (): void {
    $report = WriteOwnership::report(OwnersCatalogue::repository(), [], null);
    $digest = $report['methods']['Chatom\Documents\Internal\Services\ExtensionChildWriter::writeRow'];
    $laundered = writeOwnershipRegistries(static function (array $registries) use ($digest): array {
        $registries['legacy'][] = [
            'method' => 'Chatom\Documents\Internal\Services\ExtensionChildWriter::writeRow',
            'operations' => ['model-save', 'model-create'],
            'guard' => 'EXTERNAL_HOST_REQUIRED',
            'test' => 'tests/Arch/WriteOwnershipTest.php',
            'host_owner' => 'poll',
            'structural_digest' => $digest,
        ];

        return $registries;
    });

    $violations = implode("\n", WriteOwnership::report(OwnersCatalogue::repository(), [], $laundered)['violations']);

    expect($violations)->toContain('only the exact legacy host adapter classes may be registered')
        ->and($violations)->toContain('a first-party owner cannot be a host-compatibility owner')
        ->and($violations)->toContain('first-party migration debt and cannot be reclassified as host compatibility');
});

it('refuses nonempty migration debt in strict qualification and closure', function (): void {
    $live = writeOwnershipLive();
    $strict = WriteOwnership::strictViolations($live);
    $empty = ['seams' => [], 'adapters' => WriteOwnership::registries()['adapters'], 'legacy' => []];

    expect($strict)->not->toBe([])
        ->and(implode("\n", $strict))->toContain('write-seams.json is not empty')
        ->and(implode("\n", $strict))->toContain('migration_pending sink')
        ->and(WriteOwnership::strictViolations(['sinks' => [], 'violations' => [], 'pending' => [], 'methods' => []], $empty))->toBe([]);
});

// --- permanent external-host adapters (read/write share legacy-host-adapters.json) ---------------------------

/**
 * The probe adapter registered for `persist`, with the digests of this fixture.
 *
 * @return array<string, mixed>
 */
function writeOwnershipLegacyRow(string $method = 'persist', string $guard = 'LEGACY_HOST_OWNER_REQUIRED', string $hostOwner = 'acme-polls'): array
{
    $overlay = writeOwnershipOverlay('legacy-host-adapter');
    $class = 'Chatom\Documents\Internal\Compatibility\LegacyHostNodeStateAdapter';
    $report = WriteOwnership::report(OwnersCatalogue::repository(), $overlay);

    return [
        'method' => $class.'::'.$method,
        'operations' => ['model-save'],
        'guard' => $guard,
        'test' => 'tests/Arch/WriteOwnershipTest.php',
        'host_owner' => $hostOwner,
        'structural_digest' => $report['methods'][$class.'::'.$method],
    ];
}

it('accepts a guarded external-host adapter method and keeps the others rejected', function (): void {
    $registries = writeOwnershipRegistries(static function (array $registries): array {
        $registries['legacy'][] = writeOwnershipLegacyRow();

        return $registries;
    });
    $case = writeOwnershipCase('legacy-host-adapter', $registries);
    $byCaller = [];

    foreach ($case['sinks'] as $sink) {
        $byCaller[substr($sink['caller'], strrpos($sink['caller'], '::') + 2)] = $sink['status'];
    }

    expect($byCaller)->toBe(['persist' => 'host-adapter', 'persistUnguarded' => 'unresolved', 'persistCore' => 'foreign'])
        ->and(implode("\n", $case['violations']))->toContain('persistUnguarded')->toContain('persistCore: query-update writes physical:chatom_forum_topics owned by forum');
});

it('rejects an external-host adapter with a missing guard, a changed digest, a first-party owner or a core target', function (): void {
    $missing = writeOwnershipRegistries(static function (array $registries): array {
        $registries['legacy'][] = writeOwnershipLegacyRow(guard: 'NOT_IN_THE_METHOD');

        return $registries;
    });
    $changed = writeOwnershipRegistries(static function (array $registries): array {
        $registries['legacy'][] = [...writeOwnershipLegacyRow(), 'structural_digest' => str_repeat('b', 40)];

        return $registries;
    });
    $firstParty = writeOwnershipRegistries(static function (array $registries): array {
        $registries['legacy'][] = writeOwnershipLegacyRow(hostOwner: 'forum');

        return $registries;
    });
    $core = writeOwnershipRegistries(static function (array $registries): array {
        $registries['legacy'][] = writeOwnershipLegacyRow('persistCore');

        return $registries;
    });

    expect(implode("\n", writeOwnershipCase('legacy-host-adapter', $missing)['violations']))->toContain('the guard diagnostic does not appear in the method')
        ->and(implode("\n", writeOwnershipCase('legacy-host-adapter', $changed)['violations']))->toContain('stale entry, changed method digest')
        ->and(implode("\n", writeOwnershipCase('legacy-host-adapter', $firstParty)['violations']))->toContain('a first-party owner cannot be a host-compatibility owner')
        ->and(implode("\n", writeOwnershipCase('legacy-host-adapter', $core)['violations']))->toContain('persistCore: query-update writes physical:chatom_forum_topics owned by forum');
});
