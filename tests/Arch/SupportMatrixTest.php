<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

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

/**
 * @param  list<array<string, mixed>>  $rows
 * @param  list<string>  $ciRows
 * @return list<string>
 */
function supportMatrixConsumerGaps(array $rows, array $ciRows): array
{
    $gaps = [];

    foreach ($rows as $row) {
        $id = (string) ($row['id'] ?? '');
        $omission = trim((string) ($row['omission_rationale'] ?? ''));

        if (! in_array($id, $ciRows, true) && $omission === '') {
            $gaps[] = $id;
        }
    }

    return $gaps;
}

/** @return list<string> */
function supportMatrixCiRows(string $root): array
{
    $workflow = Yaml::parseFile($root.'/.github/workflows/ci.yml');
    $covered = [];

    foreach (['consumer-install', 'consumer-install-postgres'] as $job) {
        foreach ($workflow['jobs'][$job]['strategy']['matrix']['row'] ?? [] as $id) {
            $covered[] = (string) $id;
        }
    }

    return $covered;
}

it('covers every packed consumer row in an existing CI job or an explicit isolated-runner omission', function (): void {
    $root = dirname(__DIR__, 2);
    $matrix = json_decode((string) file_get_contents($root.'/tests/Consumer/matrix.json'), true, flags: JSON_THROW_ON_ERROR);
    $covered = supportMatrixCiRows($root);

    expect(supportMatrixConsumerGaps($matrix['rows'], $covered))->toBe([])
        ->and($covered)->toContain(
            'cell-php84-l13-sqlite-core-lowest',
            'cell-php84-l13-sqlite-forum-lowest',
            'cell-php84-l13-sqlite-forum-lifecycle',
        )
        ->and($covered)->not->toContain('cell-php84-l13-pgsql-forum-lifecycle', 'cell-php84-l13-mysql-forum-lifecycle');

    foreach ($matrix['rows'] as $row) {
        if (! str_ends_with((string) $row['id'], '-forum-lifecycle') || $row['database'] === 'sqlite') {
            continue;
        }

        expect($row['omission_rationale'])->toContain('scripts/test-consumer-db.sh')
            ->and($row['scenario'])->toBe('forum-lifecycle');
    }
});

it('rejects a consumer row with neither CI coverage nor an omission rationale', function (): void {
    $gaps = supportMatrixConsumerGaps([
        ['id' => 'cell-uncovered', 'database' => 'pgsql'],
    ], ['cell-php84-l13-sqlite-core']);

    expect($gaps)->toBe(['cell-uncovered']);
    ConformanceProofControl::verifyFindings('tests/Arch/SupportMatrixTest.php::rejects a consumer row with neither CI coverage nor an omission rationale', 'support-consumer-gap/v1', ['gaps' => $gaps]);
});
