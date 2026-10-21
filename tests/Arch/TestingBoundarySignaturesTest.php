<?php

declare(strict_types=1);

use Chatom\Testkit\Contracts\PluginContractTestCase;

test('the approved testing signature ledger covers the hook and both shipped global helpers', function (): void {
    $ledger = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/Api/testing-boundary-signatures.json'), true, flags: JSON_THROW_ON_ERROR);
    $graph = new ReflectionMethod(PluginContractTestCase::class, 'graph');
    $nodes = new ReflectionFunction('extensionsFixture');
    $spaces = new ReflectionFunction('spaceRegistryFixture');

    expect($graph->isProtected())->toBeTrue()
        ->and($nodes->getParameters()[0]->getName())->toBe('definitions')
        ->and(array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $spaces->getParameters()))->toBe(['registry', 'space'])
        ->and(array_column($ledger['changes'], 'after', 'symbol'))->toBe([
            PluginContractTestCase::class.'::graph' => 'protected graph(): '.$graph->getReturnType(),
            'extensionsFixture' => 'extensionsFixture(array $definitions): '.$nodes->getReturnType(),
            'spaceRegistryFixture' => 'spaceRegistryFixture('.$spaces->getParameters()[0]->getType().' $registry, '.$spaces->getParameters()[1]->getType().' $space): '.$spaces->getReturnType(),
        ]);

    foreach ($ledger['changes'] as $change) {
        expect($change['before'])->not->toBe($change['after'])
            ->and($change['compatibility'])->not->toBe('');
    }
});
