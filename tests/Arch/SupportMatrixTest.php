<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('preserves the declared platform requirements and their CI coverage', function (): void {
    $root = dirname(__DIR__, 2);
    $matrix = json_decode((string) file_get_contents($root.'/docs/support-matrix.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($matrix['php'])->toBe(['8.4', '8.5'])
        ->and($matrix['laravel'])->toBe(['13'])
        ->and($matrix['node'])->toBe(['22', '24'])
        ->and($matrix['databases'])->toBe([
            'pgsql' => ['versions' => ['17', '18'], 'tier' => 'primary'],
            'mysql' => ['versions' => ['8.4', '9.7'], 'tier' => 'supported'],
            'sqlite' => ['min' => '3.45', 'tier' => 'dev-only'],
            'mariadb' => ['tier' => 'unsupported'],
        ]);

    // The real gate checks the Composer constraints and every CI version axis against this declaration.
    $process = new Process([PHP_BINARY, 'scripts/support-matrix-gate.php'], $root);
    $process->mustRun();
    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['ok' => true, 'errors' => []]);
});

it('rejects lost support cells and contradictory platform declarations', function (): void {
    $process = new Process([PHP_BINARY, 'scripts/support-matrix-gate.php', 'negative'], dirname(__DIR__, 2));
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['ok' => true, 'errors' => []]);
});
