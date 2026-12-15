<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/scripts/release/surface-diff.php';
require_once __DIR__.'/Support/PublicBudget.php';
require_once dirname(__DIR__).'/Fixtures/Api/PublicBudgetFixture.php';

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\PublicBudget;
use Chatom\Tests\Fixtures\Api\BudgetCapabilityCaller;
use Chatom\Tests\Fixtures\Api\OptionalBudgetCapability;

use function Chatom\Tests\Fixtures\Api\publicBudgetFixture;

it('reports a required Implement method as breaking even when it is called optional', function (): void {
    $path = 'packages/core/resources/contracts/php-api.json';
    $old = ['types' => ['Probe' => ['kind' => 'interface', 'layer' => 'spi', 'spiKind' => 'implement', 'methods' => []]]];
    $new = $old;
    $new['types']['Probe']['methods']['required'] = 'required(): void';
    $report = sdCompare([$path => json_encode($old)], [$path => json_encode($new)]);
    expect($report->breaking)->not->toBeEmpty();
    ConformanceProofControl::verify('tests/Arch/PublicBudgetTest.php::reports a required Implement method as breaking even when it is called optional', 'public-budget/v1', ['breaking' => $report->breaking, 'outcome' => $report->breaking === [] ? 'accepted' : 'rejected', 'diagnostic' => json_encode($report->breaking, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);

});

it('requires an exact live necessity record for every real addition', function (): void {
    $root = dirname(__DIR__, 2);
    $ledger = json_decode(file_get_contents($root.'/tests/Fixtures/Api/public-additions.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($ledger['comparison_base'])->toBe('7490e2c2e65ab5e87ddd00c8588874670cf63e6a');
    $base = $candidate = $counts = [];
    foreach (glob($root.'/packages/*/resources/contracts/php-api.json') as $path) {
        $package = basename(dirname($path, 3));
        $fixture = $root.'/tests/Fixtures/Api/baseline-7490e2c2/'.$package.'.json';
        $base[$package] = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
        expect(file_get_contents($fixture))->toBe(sdShow($root, $ledger['comparison_base'], 'packages/'.$package.'/resources/contracts/php-api.json'));
        $candidate[$package] = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $counts[$package] = ['base' => sdPublicCounts($base[$package]), 'candidate' => sdPublicCounts($candidate[$package])];
    }
    expect(PublicBudget::violations($base, $candidate, $ledger['additions'], $root))->toBe([]);
    $directory = $root.'/var/quality/p5-3';

    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }
    file_put_contents($directory.'/public-counts.json', json_encode($counts, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    ConformanceProofControl::verify('tests/Arch/PublicBudgetTest.php::requires an exact live necessity record for every real addition', 'public-budget/v1', ['comparison_base' => $ledger['comparison_base'], 'counts' => $counts, 'findings' => PublicBudget::violations($base, $candidate, $ledger['additions'], $root), 'outcome' => PublicBudget::violations($base, $candidate, $ledger['additions'], $root) === [] ? 'accepted' : 'rejected', 'diagnostic' => '']);

});

it('accepts an optional capability with its concrete implementer', function (): void {
    [$base, $candidate, $record] = publicBudgetFixture();
    expect(new BudgetCapabilityCaller)->toBeInstanceOf(OptionalBudgetCapability::class)
        ->and(PublicBudget::violations($base, $candidate, [$record], dirname(__DIR__, 2)))->toBe([])
        ->and(PublicBudget::violations($base, $base, [], dirname(__DIR__, 2)))->toBe([]);
    ConformanceProofControl::verify('tests/Arch/PublicBudgetTest.php::accepts an optional capability with its concrete implementer', 'public-budget/v1', ['implementer' => (new BudgetCapabilityCaller) instanceof OptionalBudgetCapability, 'addition' => PublicBudget::violations($base, $candidate, [$record], dirname(__DIR__, 2)), 'unchanged' => PublicBudget::violations($base, $base, [], dirname(__DIR__, 2)), 'outcome' => PublicBudget::violations($base, $candidate, [$record], dirname(__DIR__, 2)) === [] ? 'accepted' : 'rejected', 'diagnostic' => '']);

});

it('rejects existing caller and proof paths that never use the recorded symbol or member', function (): void {
    $root = dirname(__DIR__, 2);
    $record = ['manifest_symbol' => '/types/Chatom\\Plugins\\PluginRegistrar/methods/auditSink'];
    expect(PublicBudget::references($root.'/examples/acme-badge/src/BadgePlugin.php', $record))->toBeFalse()
        ->and(PublicBudget::references($root.'/tests/Unit/Documents/NodeDefinitionGraphTest.php', $record))->toBeFalse()
        ->and(PublicBudget::references($root.'/tests/Unit/Plugins/ContributionIdentityCompilerTest.php', $record))->toBeTrue()
        ->and(PublicBudget::supportedReference($root.'/tests/Unit/Documents/NodeDefinitionGraphTest.php', $root.'/tests/Fixtures/Audit/AuditSinkPlugin.php', $record))->toBeFalse();
    [$base, $candidate, $record] = publicBudgetFixture();
    foreach (['caller', 'compatibility_test'] as $field) {
        $bad = $record;
        $bad[$field] = 'tests/Unit/Documents/NodeDefinitionGraphTest.php';
        expect(PublicBudget::violations($base, $candidate, [$bad], $root))->toContain('unproven '.$field.': core|'.$record['manifest_symbol']);
    }
});

it('detects a budget regression against the frozen base without resetting it', function (): void {
    require_once dirname(__DIR__, 2).'/scripts/measure-package-budgets.php';
    $base = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/Budgets/package-artifacts.json'), true, flags: JSON_THROW_ON_ERROR);
    $candidate = $base;
    $candidate['profiles']['core-only']['deterministic']['php_core_files']++;
    $observed = ['core' => packageBudgetCompare($base, $candidate, [])];
    expect($observed['core'])->toContain('core-only: unreviewed delta php_core_files');
    $candidate = $base;
    $candidate['profiles']['forum']['deterministic']['route_count']++;
    expect(packageBudgetCompare($base, $candidate, []))->toContain('forum: unreviewed delta route_count');
    ConformanceProofControl::verify('tests/Arch/PublicBudgetTest.php::detects a budget regression against the frozen base without resetting it', 'artifact-budget/v1', ['core' => $observed['core'], 'forum' => packageBudgetCompare($base, $candidate, []), 'outcome' => packageBudgetCompare($base, $candidate, []) === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", [...$observed['core'], ...packageBudgetCompare($base, $candidate, [])])]);

});

it('rejects a forged promoted_from claim for a new Implement method', function (): void {
    $root = dirname(__DIR__, 2);
    $base = ['core' => ['types' => [
        'Chatom\\Tests\\Fixtures\\Api\\OptionalBudgetCapability' => [
            'kind' => 'interface', 'layer' => 'spi', 'spiKind' => 'implement', 'methods' => [],
        ],
    ]]];
    $candidate = ['core' => ['types' => [
        'Chatom\\Tests\\Fixtures\\Api\\OptionalBudgetCapability' => [
            'kind' => 'interface', 'layer' => 'spi', 'spiKind' => 'implement',
            'methods' => ['budgetCapability' => 'budgetCapability(): string'],
        ],
    ]]];
    $record = [
        'package' => 'core',
        'symbol' => 'Chatom\\Tests\\Fixtures\\Api\\OptionalBudgetCapability::budgetCapability',
        'manifest' => 'packages/core/resources/contracts/php-api.json',
        'manifest_symbol' => '/types/Chatom\\Tests\\Fixtures\\Api\\OptionalBudgetCapability/methods/budgetCapability',
        'members' => [],
        'introduced_source' => ['path' => 'tests/Fixtures/Api/PublicBudgetFixture.php', 'start_line' => 1, 'end_line' => 10],
        'category' => 'spi.implement',
        'caller' => 'tests/Fixtures/Api/PublicBudgetFixture.php',
        'owning_package' => 'core',
        'why_existing_api_cannot_serve' => 'forged promotion fixture',
        'why_internal_is_insufficient' => 'forged promotion fixture',
        'alternative_considered' => 'forged promotion fixture',
        'evolution_strategy' => 'forged promotion fixture',
        'compatibility' => 'additive',
        'promoted_from' => 'Chatom\\Tests\\Fixtures\\Api\\NonExistentV2',
        'compatibility_test' => 'tests/Fixtures/Api/PublicBudgetFixture.php',
        'decision_reference' => 'fixture',
    ];

    expect(PublicBudget::violations($base, $candidate, [$record], $root))
        ->toContain('required Implement method is breaking: core|/types/Chatom\\Tests\\Fixtures\\Api\\OptionalBudgetCapability/methods/budgetCapability');
});
