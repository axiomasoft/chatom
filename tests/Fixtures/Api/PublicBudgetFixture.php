<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api;

interface ExistingBudgetContract
{
    public function run(): void;
}

interface OptionalBudgetCapability
{
    public function extra(): void;
}

final class BudgetCapabilityCaller implements ExistingBudgetContract, OptionalBudgetCapability
{
    public function run(): void {}

    public function extra(): void {}
}

/** A real optional capability and concrete caller, without changing the existing Implement contract. */
function publicBudgetFixture(): array
{
    $type = OptionalBudgetCapability::class;
    $base = ['core' => ['types' => [ExistingBudgetContract::class => ['kind' => 'interface', 'layer' => 'spi', 'spiKind' => 'implement', 'methods' => ['run' => 'run(): void']]]]];
    $candidate = $base;
    $candidate['core']['types'][$type] = ['kind' => 'interface', 'layer' => 'spi', 'spiKind' => 'implement', 'methods' => ['extra' => 'extra(): void']];
    $record = [
        'package' => 'core', 'symbol' => $type, 'manifest' => 'packages/core/resources/contracts/php-api.json',
        'manifest_symbol' => '/types/'.$type, 'members' => ['methods/extra'], 'category' => 'spi.implement', 'owning_package' => 'core',
        'caller' => 'tests/Fixtures/Api/PublicBudgetFixture.php::BudgetCapabilityCaller',
        'introduced_source' => ['path' => 'tests/Fixtures/Api/PublicBudgetFixture.php', 'start_line' => 13, 'end_line' => 16],
        'why_existing_api_cannot_serve' => 'Existing run() has no optional extra behavior.',
        'why_internal_is_insufficient' => 'The host supplies the optional implementation.',
        'alternative_considered' => 'Adding extra() to ExistingBudgetContract would break hosts.',
        'evolution_strategy' => 'Additive optional capability with a concrete independent implementer.',
        'compatibility' => 'additive-via-optional-interface',
        'compatibility_test' => 'tests/Arch/PublicBudgetTest.php::accepts an optional capability with its concrete implementer',
        'decision_reference' => 'docs/reference/performance.md',
    ];

    return [$base, $candidate, $record];
}
