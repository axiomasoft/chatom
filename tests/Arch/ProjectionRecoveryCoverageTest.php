<?php

declare(strict_types=1);

use Chatom\Repair\Internal\Services\ProjectionRepairRegistry;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Support\Security\ThreatMatrix;
use Chatom\Tests\TestCase;

uses(TestCase::class);

function projectionCatalogue(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/Architecture/projections.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> */
function projectionCoverageErrors(array $catalogue): array
{
    $errors = [];
    $registry = app(ProjectionRepairRegistry::class);
    $rows = $catalogue['projections'] ?? [];
    $ids = array_column($rows, 'id');
    foreach ($registry->values() as $id) {
        if (count(array_filter($ids, static fn ($found) => $found === $id)) !== 1) {
            $errors[] = 'missing or duplicate projection: '.$id;
        }
    }
    $schema = app(CompiledSchema::class);
    $recorded = [];
    $owners = OwnersCatalogue::repository();
    foreach ($rows as $row) {
        $id = $row['id'];
        $rebuilder = $registry->find($id);

        if ($rebuilder === null || $rebuilder::class !== $row['rebuilder']) {
            $errors[] = 'wrong rebuilder: '.$id;

            continue;
        }

        if ($rebuilder->rebuildable() !== ($row['mode'] !== 'authoritative')) {
            $errors[] = 'wrong recovery policy: '.$id;
        }
        foreach (['owner', 'tables', 'authoritative', 'writer', 'check', 'drift', 'idempotent_apply', 'positive', 'negative'] as $field) {
            if (empty($row[$field])) {
                $errors[] = $id.': missing '.$field;
            }
        }
        $root = $owners->sourceRoots()[$row['owner']] ?? '';
        $writer = dirname(__DIR__, 2).'/'.$row['writer'];

        if ($root === '' || ! str_starts_with($writer, $root.'/') || ! is_file($writer)) {
            $errors[] = 'foreign or missing writer: '.$id;
        }
        $spaceId = $row['owner'] === 'forum' ? 'forum' : 'default';
        $space = $schema->space($spaceId);
        $runner = app(SchemaStepRunner::class);
        $recorded[$spaceId] ??= $runner->record($space, $schema->plan($spaceId), $runner->connection($space));
        foreach ($row['tables'] as $table => $fields) {
            $component = $schema->tableOwners()[$table] ?? null;
            $componentOwners = [];
            foreach ($owners->owners() as $owner) {
                foreach ($owners->category($owner, 'schema-components') as $owned) {
                    $componentOwners[$owned] = $owner;
                }
            }

            if (($componentOwners[$component ?? ''] ?? null) !== $row['owner']) {
                $errors[] = 'foreign projection table: '.$id.' '.$table;
            }
            foreach ($fields as $field) {
                if (! isset($recorded[$spaceId]->tables[$space->databaseTable($table)]['columns'][$field])) {
                    $errors[] = 'missing projection field: '.$id.' '.$table.'.'.$field;
                }
            }
        }
        foreach ([...$row['positive'], ...$row['negative'], $row['idempotent_apply']] as $proof) {
            if (! ThreatMatrix::hasCase($proof)) {
                $errors[] = 'missing recovery case: '.$id.' '.$proof;
            }
        }
    }
    foreach ($catalogue['derived'] ?? [] as $derived) {
        foreach (['positive', 'negative'] as $control) {
            foreach ($derived[$control] ?? [] as $proof) {
                if (! ThreatMatrix::hasCase($proof)) {
                    $errors[] = 'missing derived recovery case: '.$derived['id'].' '.$proof;
                }
            }
        }
    }

    return $errors;
}

function recoveryMatrixDisposition(array $scenario, string $engine, string $result): string
{
    $rule = $scenario['engines'][$engine] ?? [];

    if (($rule['requirement'] ?? '') === 'not_applicable' && ! empty($rule['reason'])) {
        return 'not_applicable';
    }

    return match ($result) {
        'passed' => 'proven',
        'skipped' => 'skipped_required',
        default => 'not_proven',
    };
}

it('maps the live schema and contribution projection catalogue to owning writers rebuilders and exact cases', function (): void {
    $proofObservations = [];
    expect(ConformanceProofControl::observeFindings(projectionCoverageErrors(projectionCatalogue()), $proofObservations, 'attempt-1'))->toBe([]);
    ConformanceProofControl::verifyFindings('tests/Arch/ProjectionRecoveryCoverageTest.php::maps the live schema and contribution projection catalogue to owning writers rebuilders and exact cases', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('detects a missing projection foreign writer wrong schema field and absent recovery control', function (): void {
    $proofObservations = [];
    $catalogue = projectionCatalogue();
    expect(ConformanceProofControl::observeFindings(projectionCoverageErrors($catalogue), $proofObservations, 'live'))->toBe([]);
    $missing = $catalogue;
    array_shift($missing['projections']);
    expect(ConformanceProofControl::observeFindings(projectionCoverageErrors($missing), $proofObservations, 'missing-projection'))->toContain('missing or duplicate projection: PRJ-ACTIVITY');
    $foreign = $catalogue;
    $foreign['projections'][0]['writer'] = 'packages/forum/src/ForumPlugin.php';
    expect(ConformanceProofControl::observeFindings(projectionCoverageErrors($foreign), $proofObservations, 'foreign-writer'))->toContain('foreign or missing writer: PRJ-ACTIVITY');
    $field = $catalogue;
    $field['projections'][0]['tables']['channels'][] = 'invented_field';
    expect(ConformanceProofControl::observeFindings(projectionCoverageErrors($field), $proofObservations, 'wrong-field'))->toContain('missing projection field: PRJ-ACTIVITY channels.invented_field');
    $empty = $catalogue;
    $empty['projections'][0]['negative'] = [];
    expect(ConformanceProofControl::observeFindings(projectionCoverageErrors($empty), $proofObservations, 'absent-recovery-control'))->toContain('PRJ-ACTIVITY: missing negative');
    ConformanceProofControl::verifyFindings('tests/Arch/ProjectionRecoveryCoverageTest.php::detects a missing projection foreign writer wrong schema field and absent recovery control', 'projection-coverage/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('requires exact lifecycle lock replay and configured durable push cases on every applicable engine', function (): void {
    $catalogue = projectionCatalogue();
    $scenarios = [...$catalogue['database_matrix'], ...$catalogue['additional_server_scenarios']];
    $ids = array_column($scenarios, 'id');
    $proofObservations = ['scenarios' => $ids, 'engines' => []];
    foreach (['fresh-install', 'append-upgrade', 'disable', 'remove-code-reinstall', 'uninstall-dependency', 'uninstall-dry-run',
        'named-separate-alias-space', 'populated-identity-change', 'projection-rebuild', 'delivery-leases', 'lost-wake-send-ack',
        'locked-oldest-row', 'production-ranking-locks', 'current-snapshot-revocation', 'node-current-read', 'node-replay',
        'push-activation', 'push-readiness', 'push-kill-recovery', 'concurrent-vote-accept', 'moderation-race', 'deadlock-retry'] as $id) {
        expect(count(array_filter($ids, static fn ($found) => $found === $id)))->toBe(1, $id);
    }
    foreach ($scenarios as $scenario) {
        expect(ThreatMatrix::hasCase($scenario['proof']))->toBeTrue($scenario['proof']);
        $proofObservations['engines'][$scenario['id']] = [];
        foreach (['sqlite', 'pgsql', 'mysql'] as $engine) {
            $rule = $scenario['engines'][$engine];
            expect($rule['requirement'])->toBeIn(['required', 'not_applicable']);
            $proofObservations['engines'][$scenario['id']][$engine] = ['requirement' => $rule['requirement'],
                'skipped' => recoveryMatrixDisposition($scenario, $engine, 'skipped'), 'missing' => recoveryMatrixDisposition($scenario, $engine, 'missing'),
                'passed' => recoveryMatrixDisposition($scenario, $engine, 'passed')];

            if ($rule['requirement'] === 'not_applicable') {
                expect($engine)->toBe('sqlite')->and($rule['reason'])->not->toBeEmpty();
            } else {
                expect(recoveryMatrixDisposition($scenario, $engine, 'skipped'))->toBe('skipped_required')
                    ->and(recoveryMatrixDisposition($scenario, $engine, 'missing'))->toBe('not_proven')
                    ->and(recoveryMatrixDisposition($scenario, $engine, 'passed'))->toBe('proven');
            }
        }
    }
    ConformanceProofControl::verify('tests/Arch/ProjectionRecoveryCoverageTest.php::requires exact lifecycle lock replay and configured durable push cases on every applicable engine', 'projection-recovery-matrix/v1',
        [...$proofObservations, 'outcome' => 'accepted', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('never counts a required server skip or a missing receipt as recovery proof', function (): void {
    $lock = array_find(projectionCatalogue()['database_matrix'], static fn ($row) => $row['id'] === 'production-ranking-locks');
    expect(recoveryMatrixDisposition($lock, 'sqlite', 'skipped'))->toBe('not_applicable')
        ->and(recoveryMatrixDisposition($lock, 'pgsql', 'skipped'))->toBe('skipped_required')
        ->and(recoveryMatrixDisposition($lock, 'mysql', 'missing'))->toBe('not_proven');
    $dispositions = ['sqlite_skipped' => recoveryMatrixDisposition($lock, 'sqlite', 'skipped'),
        'pgsql_skipped' => recoveryMatrixDisposition($lock, 'pgsql', 'skipped'), 'mysql_missing' => recoveryMatrixDisposition($lock, 'mysql', 'missing')];
    ConformanceProofControl::verify('tests/Arch/ProjectionRecoveryCoverageTest.php::never counts a required server skip or a missing receipt as recovery proof', 'projection-recovery-matrix/v1',
        [...$dispositions, 'outcome' => in_array('proven', $dispositions, true) ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $dispositions)], $this->dataName() === '' ? null : $this->dataName());
});
