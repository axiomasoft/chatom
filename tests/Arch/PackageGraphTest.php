<?php

declare(strict_types=1);

use Chatom\Documents\Internal\Compatibility\FirstPartyOwners;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Arch\Support\OwnershipGuards;
use Chatom\Tests\Arch\Support\PackageGraph;
use Chatom\Tests\Arch\Support\ReadBoundary;
use Chatom\Tests\Arch\Support\WriteOwnership;
use Illuminate\Database\Eloquent\Model;

require_once dirname(__DIR__, 2).'/scripts/architecture-conformance.php';

/** @return list<array{source_file: string, source_class: string, target_fqcn: string, kind: string, owner: string, reason: string, removal: string, occurrences?: int}> */
function packageGraphAllowlist(): array
{
    return [];
}

/** @return array<string, string> */
function packageGraphOverlay(string $case): array
{
    return OwnershipGuards::overlay(__DIR__.'/fixtures/package-graph/'.$case);
}

/** @param array<string, string> $overlay */
function packageGraph(array $overlay = []): PackageGraph
{
    return new PackageGraph(OwnersCatalogue::repository(), $overlay);
}

/** @return array<string, string> */
function packageGraphRequiredForum(): array
{
    return [
        'packages/poll/composer.json' => json_encode([
            'require' => ['axiomasoft/chatom' => '^1.0', 'axiomasoft/chatom-forum' => '^1.0'],
            'require-dev' => ['axiomasoft/chatom-testkit' => '^1.0'],
        ], JSON_THROW_ON_ERROR),
    ];
}

test('package graph covers every catalogue owner with no violations or allowances', function (): void {
    $graph = packageGraph();

    expect(array_keys($graph->edges()))->toBe(OwnersCatalogue::repository()->owners())
        ->and(conformanceRatchetFindings(CONFORMANCE_PACKAGE_GRAPH_BASELINE, packageGraphAllowlist()))->toBe([])
        ->and($graph->violations(packageGraphAllowlist()))->toBe([]);
    ConformanceProofControl::verify('tests/Arch/PackageGraphTest.php::package graph covers every catalogue owner with no violations or allowances', 'package-graph/v1', ['owners' => array_keys($graph->edges()), 'edges' => $graph->edges(), 'ratchet' => conformanceRatchetFindings(CONFORMANCE_PACKAGE_GRAPH_BASELINE, packageGraphAllowlist()), 'findings' => $graph->violations(packageGraphAllowlist()), 'outcome' => $graph->violations(packageGraphAllowlist()) === [] ? 'accepted' : 'rejected', 'diagnostic' => '']);

});

test('Forum runtime consumes owner ports without a sibling package dependency', function (): void {
    $proofObservations = [];
    $graph = packageGraph();

    expect($graph->edges()['forum'])->toBe(['core'])
        ->and(ConformanceProofControl::observeFindings($graph->violations(packageGraphAllowlist()), $proofObservations, 'attempt-1'))->toBe([]);
    ConformanceProofControl::verifyFindings('tests/Arch/PackageGraphTest.php::Forum runtime consumes owner ports without a sibling package dependency', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('all firstparty features consume classified owner ports with no migration debt', function (): void {
    $catalogue = OwnersCatalogue::repository();
    expect(packageGraph()->violations(packageGraphAllowlist()))->toBe([])
        ->and(ReadBoundary::strictViolations(ReadBoundary::report($catalogue)))->toBe([])
        ->and(WriteOwnership::strictViolations(WriteOwnership::report($catalogue)))->toBe([]);
    $owners = ['core'];
    foreach ($catalogue->owners() as $owner) {
        array_push($owners, ...$catalogue->category($owner, 'plugin-ids'));
    }
    expect(FirstPartyOwners::ids())->toEqualCanonicalizing(array_values(array_unique($owners)));
    expect(FirstPartyOwners::contains('', CounterExtension::class))->toBeTrue()
        ->and(FirstPartyOwners::contains('', Model::class))->toBeFalse();
    ConformanceProofControl::verify('tests/Arch/PackageGraphTest.php::all firstparty features consume classified owner ports with no migration debt', 'owner-ports/v1', ['graph' => packageGraph()->violations(packageGraphAllowlist()), 'read' => ReadBoundary::strictViolations(ReadBoundary::report($catalogue)), 'write' => WriteOwnership::strictViolations(WriteOwnership::report($catalogue)), 'owners' => FirstPartyOwners::ids(), 'host_counter' => FirstPartyOwners::contains('', CounterExtension::class), 'foreign_model' => FirstPartyOwners::contains('', Model::class), 'outcome' => packageGraph()->violations(packageGraphAllowlist()) === [] ? 'accepted' : 'rejected', 'diagnostic' => '']);

});

test('package graph checks each shipped Composer autoload file for foreign Internal references', function (string $file): void {
    $proofObservations = [];
    $violations = ConformanceProofControl::observeFindings(packageGraph([$file => '<?php use Chatom\\Spaces\\Internal\\SpaceRegistry;'])->violations(), $proofObservations, 'attempt-1');

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toStartWith('PKG-GRAPH-2 owner=testkit '.$file.':1 ')
        ->toContain('foreign Internal type Chatom\\Spaces\\Internal\\SpaceRegistry');
    ConformanceProofControl::verifyFindings('tests/Arch/PackageGraphTest.php::package graph checks each shipped Composer autoload file for foreign Internal references', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with([
    'configuration helpers' => 'packages/testkit/fixtures/ConfigurationFixtures.php',
    'viewer helpers' => 'packages/testkit/fixtures/ViewerProjectionFixtures.php',
]);

test('package graph fails closed for a missing declared autoload file', function (): void {
    $file = 'packages/testkit/composer.json';
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/'.$file), true, flags: JSON_THROW_ON_ERROR);
    $manifest['autoload']['files'][] = 'fixtures/Missing.php';

    expect(fn () => packageGraph([$file => json_encode($manifest, JSON_THROW_ON_ERROR)])->scan())
        ->toThrow(InvalidArgumentException::class, 'Missing shipped autoload file packages/testkit/fixtures/Missing.php');
});

test('package graph checks shipped worker scripts as production sources', function (): void {
    $proofObservations = [];
    $file = 'packages/testkit/bin/InjectedInternal.php';
    $violations = ConformanceProofControl::observeFindings(packageGraph([$file => '<?php use Chatom\\Operations\\Internal\\Data\\ReceiptIntent;'])->violations(), $proofObservations, 'attempt-1');

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toStartWith('PKG-GRAPH-2 owner=testkit '.$file.':1 ')
        ->toContain('foreign Internal');
    ConformanceProofControl::verifyFindings('tests/Arch/PackageGraphTest.php::package graph checks shipped worker scripts as production sources', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('package graph has all seven negative fixtures', function (): void {
    $cases = array_map('basename', glob(__DIR__.'/fixtures/package-graph/G*', GLOB_ONLYDIR) ?: []);
    sort($cases);

    expect($cases)->toBe(array_map(static fn (int $n): string => "G{$n}", range(1, 7)));
});

test('package graph rejects each negative overlay with owner file line and rule', function (string $case, string $owner, string $file, string $rule, string $detail): void {
    $overlay = packageGraphOverlay($case);
    $violations = packageGraph($overlay)->violations(packageGraphAllowlist());
    $matches = array_filter($violations, static fn (string $violation): bool => preg_match(
        '/^'.preg_quote("{$rule} owner={$owner} {$file}:", '/').'[1-9][0-9]* /', $violation,
    ) === 1 && str_contains($violation, $detail));

    expect($matches)->not->toBe([], "{$case} did not trigger {$rule}: ".json_encode($violations));

    foreach ($violations as $violation) {
        expect(array_filter(array_keys($overlay), static fn (string $path): bool => str_contains($violation, $path.':')))
            ->not->toBe([], "{$case} unexpectedly changed the live tree: {$violation}");
    }

    if ($case === 'G7') {
        expect($violations)->toHaveCount(1)
            ->and(packageGraph($overlay)->edges(tests: true)['forum'])->toContain('attachments')
            ->and(packageGraph($overlay)->edges()['forum'])->not->toContain('attachments');
    }
    ConformanceProofControl::verifyFindings('tests/Arch/PackageGraphTest.php::package graph rejects each negative overlay with owner file line and rule', 'package-graph-negative/v1', ['violations' => $violations], $this->dataName());

})->with([
    'G1 undeclared poll to forum import' => ['G1', 'poll', 'packages/poll/src/Internal/InjectedForumImport.php', 'PKG-GRAPH-1', 'Chatom\\Forum\\Enums\\ForumProjection'],
    'G2 foreign attachments Internal' => ['G2', 'forum', 'packages/forum/src/Internal/InjectedAttachmentImport.php', 'PKG-GRAPH-2', 'foreign Internal'],
    'G3 required owners form a cycle' => ['G3', 'a', 'packages/a/composer.json', 'PKG-GRAPH-3', 'a -> b -> a'],
    'G4 core requires a feature' => ['G4', 'core', 'packages/core/composer.json', 'PKG-GRAPH-3', 'core requires axiomasoft/chatom-forum'],
    'G5 suggested attachments grant no runtime edge' => ['G5', 'voice-message', 'packages/voice-message/src/Internal/InjectedSuggestedImport.php', 'PKG-GRAPH-4', 'suggest grants no import'],
    'G6 forum names another plugin' => ['G6', 'forum', 'packages/forum/src/Internal/InjectedForeignPlugin.php', 'PKG-GRAPH-6', 'chatom.webhooks'],
    'G7 require-dev still forbids Internal in tests' => ['G7', 'forum', 'packages/forum/tests/InjectedInternalImport.php', 'PKG-GRAPH-2', 'foreign Internal'],
]);

test('package graph follows require for every reference form', function (string $source): void {
    $proofObservations = [];
    $path = 'packages/poll/src/Internal/InjectedReference.php';
    $overlay = [$path => "<?php\nnamespace Chatom\\Poll\\Internal;\n".$source];
    $violations = packageGraph($overlay)->violations(packageGraphAllowlist());

    expect($violations)->not->toBe([]);

    foreach ($violations as $violation) {
        expect($violation)->toStartWith('PKG-GRAPH-1 owner=poll '.$path.':');
    }

    expect(ConformanceProofControl::observeFindings(packageGraph($overlay + packageGraphRequiredForum())->violations(packageGraphAllowlist()), $proofObservations, 'attempt-1'))->toBe([]);
    ConformanceProofControl::verifyFindings('tests/Arch/PackageGraphTest.php::package graph follows require for every reference form', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with([
    'use' => ['use Chatom\\Forum\\Enums\\ForumProjection;'],
    'group use' => ['use Chatom\\Forum\\Enums\\{ForumProjection};'],
    'fully qualified class constant' => ['$type = \\Chatom\\Forum\\Enums\\ForumProjection::class;'],
    'aliased class constant' => ['use Chatom\\Forum\\Enums\\ForumProjection as Projection; $type = Projection::class;'],
    'literal FQCN' => ["\$type = 'Chatom\\\\Forum\\\\Enums\\\\ForumProjection';"],
    'class_exists' => ["class_exists('\\\\Chatom\\\\Forum\\\\Enums\\\\ForumProjection');"],
]);

test('package graph requires public classification even for a required owner', function (): void {
    $path = 'packages/poll/src/Internal/InjectedUnclassified.php';
    $overlay = packageGraphRequiredForum() + [$path => '<?php use Chatom\\Forum\\Tests\\UnclassifiedGraphType;'];

    // A loaded class without either attribute proves classification rather than mere class existence.
    $loader = static function (string $class): void {
        if ($class === 'Chatom\\Forum\\Tests\\UnclassifiedGraphType') {
            require_once __DIR__.'/fixtures/package-graph/G1/packages/forum/tests/Fixtures/UnclassifiedGraphType.php';
        }
    };
    spl_autoload_register($loader);

    try {
        $violations = packageGraph($overlay)->violations(packageGraphAllowlist());
        expect($violations)->toHaveCount(1)
            ->and($violations[0])->toStartWith('PKG-GRAPH-2 owner=poll '.$path.':')
            ->toContain('not #[Api]/#[Spi]');
    } finally {
        spl_autoload_unregister($loader);
    }
});

test('package graph grants require-dev public imports only to tests', function (): void {
    $overlay = packageGraphOverlay('G7');
    $test = 'packages/forum/tests/InjectedInternalImport.php';
    $source = '<?php use Chatom\\Attachments\\Models\\Attachment;';
    $overlay[$test] = $source;

    expect(packageGraph($overlay)->violations(packageGraphAllowlist()))->toBe([]);

    $path = 'packages/forum/src/Internal/InjectedDevImport.php';
    $overlay[$path] = $source;
    $violations = packageGraph($overlay)->violations(packageGraphAllowlist());

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toStartWith('PKG-GRAPH-1 owner=forum '.$path.':');
});

test('package graph permits foreign plugin ids only in composition tests and fixtures', function (string $directory): void {
    $path = 'packages/forum/tests/'.$directory.'/InjectedPluginId.php';
    $source = "<?php \$plugin = 'chatom.webhooks';";

    expect(packageGraph([$path => $source])->violations(packageGraphAllowlist()))->toBe([]);
})->with(['Integration/Composition', 'Fixtures', 'fixtures']);

test('package graph restricts schema component dependencies to required owners', function (): void {
    $path = 'packages/poll/src/Internal/InjectedComponent.php';
    $source = "<?php class InjectedComponent { public function dependsOn(): array { return ['forum']; } }";
    $overlay = [$path => $source];
    $violations = packageGraph($overlay)->violations(packageGraphAllowlist());

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toStartWith('PKG-GRAPH-5 owner=poll '.$path.':');
    expect(packageGraph($overlay + packageGraphRequiredForum())->violations(packageGraphAllowlist()))->toBe([]);
});

test('package graph limits schema component dependencies to core and required owners', function (string $path, string $returns, string $owner, string $detail): void {
    $source = "<?php class InjectedComponent { public function dependsOn(): array { return {$returns}; } }";
    $violations = packageGraph([$path => $source])->violations(packageGraphAllowlist());

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toStartWith("PKG-GRAPH-5 owner={$owner} {$path}:")
        ->toContain($detail);
    ConformanceProofControl::verifyFindings('tests/Arch/PackageGraphTest.php::package graph limits schema component dependencies to core and required owners', 'package-graph-schema-negative/v1', ['findings' => $violations], $this->dataName());
})->with([
    'core names a module component' => ['packages/core/src/Schema/Internal/InjectedComponent.php', "['forum']", 'core', 'dependsOn component forum'],
    'a require-dev owner is not required' => ['packages/forum/src/Internal/InjectedComponent.php', "['core', 'attachments']", 'forum', 'dependsOn component attachments'],
    'an unregistered component' => ['packages/poll/src/Internal/InjectedComponent.php', "['core', 'ghost']", 'poll', 'dependsOn component ghost'],
    'a dynamic return' => ['packages/poll/src/Internal/InjectedComponent.php', '$this->dependencies', 'poll', 'string literals'],
    'a constant return' => ['packages/poll/src/Internal/InjectedComponent.php', 'self::DEPENDENCIES', 'poll', 'string literals'],
    'a constant entry' => ['packages/poll/src/Internal/InjectedComponent.php', '[self::OTHER]', 'poll', 'string literals'],
    'a spread entry' => ['packages/poll/src/Internal/InjectedComponent.php', "[...['forum']]", 'poll', 'string literals'],
]);

test('package graph ratchet rejects stale and duplicate identities and missing rationale', function (): void {
    $overlay = packageGraphOverlay('G7');
    $path = 'packages/forum/tests/InjectedInternalImport.php';
    $entry = [
        'source_file' => $path, 'source_class' => '',
        'target_fqcn' => 'Chatom\\Attachments\\Internal\\Models\\DefaultAttachment',
        'kind' => 'import', 'owner' => 'forum', 'reason' => 'Synthetic ratchet control', 'removal' => 'End of this control',
    ];
    $allowlist = [...packageGraphAllowlist(), $entry];

    expect(packageGraph($overlay)->violations($allowlist))->toBe([]);

    $overlay[$path] = '<?php';
    $stale = packageGraph($overlay)->violations($allowlist);
    expect($stale)->toHaveCount(1)
        ->and($stale[0])->toContain('stale allowlist identity', $path);

    foreach ([$entry, array_replace($entry, ['reason' => '']), array_replace($entry, ['removal' => ''])] as $invalid) {
        $violations = packageGraph(packageGraphOverlay('G7'))->violations([...$allowlist, $invalid]);
        expect(implode("\n", $violations))->toContain('invalid or duplicate allowlist identity');
    }
});

test('package graph ratchet keeps every identity field significant', function (string $field, string $value): void {
    $overlay = packageGraphOverlay('G7');
    $entry = [
        'source_file' => 'packages/forum/tests/InjectedInternalImport.php', 'source_class' => '',
        'target_fqcn' => 'Chatom\\Attachments\\Internal\\Models\\DefaultAttachment',
        'kind' => 'import', 'owner' => 'forum', 'reason' => 'Synthetic ratchet control', 'removal' => 'End of this control',
    ];
    $entry[$field] = $value;
    $violations = packageGraph($overlay)->violations([...packageGraphAllowlist(), $entry]);
    $diagnostics = implode("\n", $violations);

    expect($diagnostics)->toContain('foreign Internal', 'stale allowlist identity');
})->with([
    'file' => ['source_file', 'packages/forum/tests/AnotherFile.php'],
    'class' => ['source_class', 'Chatom\\Forum\\Tests\\AnotherClass'],
    'target' => ['target_fqcn', 'Chatom\\Attachments\\Internal\\AnotherType'],
    'kind' => ['kind', 'string-fqcn'],
    'owner' => ['owner', 'voice-message'],
]);

test('package graph rejects an aliased foreign Internal import in a package test bootstrap', function (): void {
    $path = 'packages/attachments/tests/TestCase.php';
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
    $source = str_replace(
        'abstract class TestCase',
        "use Chatom\\Testkit\\Internal\\Providers\\TestActorProvider as AdditionalActorProvider;\n\nabstract class TestCase",
        $source,
        $replacements,
    );

    expect($replacements)->toBe(1);

    $proofObservations = [];
    $violations = ConformanceProofControl::observeFindings(packageGraph([$path => $source])->violations(packageGraphAllowlist()), $proofObservations, 'attempt-1');

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toStartWith('PKG-GRAPH-2 owner=attachments '.$path.':12 ')
        ->toContain('foreign Internal type Chatom\\Testkit\\Internal\\Providers\\TestActorProvider');
    ConformanceProofControl::verifyFindings('tests/Arch/PackageGraphTest.php::package graph rejects an aliased foreign Internal import in a package test bootstrap', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('package graph ratchet consumes a fixed number of occurrences per identity', function (): void {
    $path = 'packages/forum/tests/InjectedInternalImport.php';
    $target = 'Chatom\\Attachments\\Internal\\Models\\DefaultAttachment';
    $entry = [
        'source_file' => $path, 'source_class' => '', 'target_fqcn' => $target,
        'kind' => 'import', 'owner' => 'forum', 'reason' => 'Synthetic ratchet control', 'removal' => 'End of this control',
        'occurrences' => 2,
    ];
    $allowlist = [...packageGraphAllowlist(), $entry];
    $source = "<?php\nuse {$target} as FirstAttachment;\nuse {$target} as SecondAttachment;\n";

    expect(packageGraph([$path => $source])->violations($allowlist))->toBe([]);

    $violations = packageGraph([$path => $source."use {$target} as ThirdAttachment;\n"])->violations($allowlist);

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toStartWith('PKG-GRAPH-2 owner=forum '.$path.':4 ')
        ->toContain('foreign Internal');

    $stale = packageGraph([$path => "<?php\nuse {$target};\n"])->violations($allowlist);

    expect($stale)->toHaveCount(1)
        ->and($stale[0])->toContain('stale allowlist identity', '1 unmatched occurrences');

    foreach ([0, -1] as $invalid) {
        $violations = packageGraph([$path => $source])->violations([...packageGraphAllowlist(), array_replace($entry, ['occurrences' => $invalid])]);
        expect(implode("\n", $violations))->toContain('invalid or duplicate allowlist identity');
    }
});

test('package graph ratchet accepts the frozen baseline and shrinking occurrence identities', function (): void {
    $entry = ['source_file' => 'packages/forum/tests/InjectedInternalImport.php', 'source_class' => '',
        'target_fqcn' => 'Chatom\\Attachments\\Internal\\Models\\DefaultAttachment', 'kind' => 'import', 'owner' => 'forum',
        'reason' => 'Synthetic frozen baseline control', 'removal' => 'End of control', 'occurrences' => 2];
    $observed = [
        'unchanged' => conformanceRatchetFindings([$entry], [$entry]),
        'fewer_occurrences' => conformanceRatchetFindings([$entry], [array_replace($entry, ['occurrences' => 1])]),
        'removed' => conformanceRatchetFindings([$entry], []),
        'repository' => conformanceRatchetFindings(CONFORMANCE_PACKAGE_GRAPH_BASELINE, packageGraphAllowlist()),
    ];
    $findings = array_merge(...array_values($observed));
    ConformanceProofControl::verify('tests/Arch/PackageGraphTest.php::package graph ratchet accepts the frozen baseline and shrinking occurrence identities',
        'package-ratchet/v1', [...$observed, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", array_column($findings, 0))]);
});

test('package graph ratchet compares a widened current snapshot with the frozen occurrence baseline', function (): void {
    $path = 'packages/forum/tests/InjectedInternalImport.php';
    $target = 'Chatom\\Attachments\\Internal\\Models\\DefaultAttachment';
    $entry = ['source_file' => $path, 'source_class' => '', 'target_fqcn' => $target, 'kind' => 'import', 'owner' => 'forum',
        'reason' => 'Synthetic frozen baseline control', 'removal' => 'End of control', 'occurrences' => 2];
    $source = "<?php\nuse {$target} as A;\nuse {$target} as B;\nuse {$target} as C;\n";
    $widened = [array_replace($entry, ['occurrences' => 3])];

    // A scanner/current-snapshot comparison alone goes green, despite the extra occurrence.
    expect(packageGraph([$path => $source])->violations($widened))->toBe([])
        ->and(conformanceRatchetFindings([$entry], $widened)[0][0])->toBe('RATCHET_WIDENED')
        ->and(conformanceRatchetFindings([$entry], [$entry]))->toBe([])
        ->and(conformanceRatchetFindings([$entry], []))->toBe([])
        ->and(conformanceRatchetFindings(CONFORMANCE_PACKAGE_GRAPH_BASELINE, [$entry])[0][0])->toBe('RATCHET_WIDENED');
    ConformanceProofControl::verify('tests/Arch/PackageGraphTest.php::package graph ratchet compares a widened current snapshot with the frozen occurrence baseline', 'package-ratchet/v1', ['scanner' => packageGraph([$path => $source])->violations($widened), 'widened' => conformanceRatchetFindings([$entry], $widened), 'unchanged' => conformanceRatchetFindings([$entry], [$entry]), 'shrinking' => conformanceRatchetFindings([$entry], []), 'frozen' => conformanceRatchetFindings(CONFORMANCE_PACKAGE_GRAPH_BASELINE, [$entry]), 'outcome' => conformanceRatchetFindings([$entry], $widened) === [] ? 'accepted' : 'rejected', 'diagnostic' => conformanceRatchetFindings([$entry], $widened)[0][0] ?? '']);

});
