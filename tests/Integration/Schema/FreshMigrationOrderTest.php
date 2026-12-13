<?php

declare(strict_types=1);

use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Schema\ChildStep;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Fixtures\Schema\StateStep;

it('orders default baseline files before the forum companion steps', function (): void {
    $root = dirname(__DIR__, 3);
    $files = app('migrator')->getMigrationFiles(app('migrator')->paths());
    $default = array_filter($files, static fn (string $path): bool => str_starts_with($path, $root.'/packages/'));
    // Durable delivery/agent/push and the reviewed private-hide/file-order/index corrections append to V1.
    expect($default)->toHaveCount(24);
    $expected = array_map(static fn ($step): string => $step->migration, app(CompiledSchema::class)->plan('default'));
    expect(array_keys($default))->toBe($expected);
    $forum = array_filter(app(CompiledSchema::class)->plan('forum'), static fn ($step): bool => $step->component === 'forum');
    expect($forum)->toHaveCount(18); // Search projection, durable read frontier and composite indexes append to V1.
    foreach ($forum as $step) {
        expect(substr($step->step, 11, 6))->toBeGreaterThan('000302');
    }
    expect(array_values(array_intersect(array_column(app(CompiledSchema::class)->plan('default'), 'step'), [
        '2026_10_24_000001_create_outbox_deliveries',
        '2026_10_24_000010_create_agent_reply_slots',
        '2026_10_24_000011_create_agent_reply_changes',
        '2026_10_24_000020_add_notification_join_position',
    ])))->toBe([
        '2026_10_24_000001_create_outbox_deliveries',
        '2026_10_24_000010_create_agent_reply_slots',
        '2026_10_24_000011_create_agent_reply_changes',
        '2026_10_24_000020_add_notification_join_position',
    ]);
});

it('rejects an early or timestamp-colliding dependent step before migrations can be emitted', function (string $step): void {
    $proofObservations = [];
    $core = new FixtureComponent('core', ['space_state'], ['2026_10_01_000002_create_space_state' => StateStep::class]);
    $child = new FixtureComponent('notes', ['notes'], [$step => ChildStep::class], ['core']);
    expect(ConformanceProofControl::observeException(fn () => (new SchemaCompiler)->compile([$core, $child], [], []), $proofObservations, 'attempt-1'))
        ->toThrow(InvalidSchemaException::class, 'dependency [core]');
    ConformanceProofControl::verifyExceptions('tests/Integration/Schema/FreshMigrationOrderTest.php::rejects an early or timestamp-colliding dependent step before migrations can be emitted', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with(['2026_10_01_000001_create_notes', '2026_10_01_000002_create_notes']);
