<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Data\OperationResult;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Plugins\Ops\PersistTouch;
use Chatom\Tests\Fixtures\Plugins\Ops\TouchCommand;
use Chatom\Tests\Fixtures\Plugins\Ops\Touched;
use Chatom\Tests\Fixtures\Plugins\Ops\WithOpsPlugin;
use Illuminate\Database\Schema\Blueprint;

uses(WithOpsPlugin::class);

// An isolated space owns the receipt, outbox and plugin tables, so the run uses the space connection on
// SQLite, PostgreSQL and MySQL without wrapping DDL in a test transaction.
beforeEach(function (): void {
    IsolatedSpaceDatabase::register('ops_testing');
    $this->space = spaceRegistryFixture(
        app(SpaceRegistry::class),
        (new Space)->id('ops')->connection('ops_testing')->tablePrefix('ops_chat'),
    )->get('ops');
    $this->connection = app(SpaceTransactions::class)->connection($this->space->spaceId());
    // The installed webhooks companion fans out every outbox row of the space.
    foreach (['receipts', 'outbox', 'webhook_endpoints', 'webhook_deliveries'] as $entity) {
        (new SchemaFixtures)->table(space: $this->space, entity: $entity);
    }
    $this->connection->getSchemaBuilder()->create('ops_touches', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('label');
    });
});

afterEach(function (): void {
    foreach (['ops_touches', ...array_map($this->space->table(...), ['webhook_deliveries', 'webhook_endpoints', 'outbox', 'receipts', 'space_state'])] as $table) {
        $this->connection->getSchemaBuilder()->dropIfExists($table);
    }
    IsolatedSpaceDatabase::tearDown();
});

function runTouch(TouchCommand $command, string $actor = '1'): OperationResult
{
    return app(Operations::class)->run('ops.touch', SpaceId::from('ops'), ActorRef::of('user', $actor), $command);
}

/** @return array{rows: int, outbox: int, receipts: int} */
function touchState(): array
{
    $connection = test()->connection;

    return [
        'rows' => $connection->table('ops_touches')->count(),
        'outbox' => $connection->table(test()->space->table('outbox'))->where('event', 'extension.updated')->count(),
        'receipts' => $connection->table(test()->space->table('receipts'))->where('operation', 'ops.touch')->count(),
    ];
}

it('compiles the plugin operation inside the core envelope', function (): void {
    $pipeline = app(RuntimeDefinitions::class)->pipelines->get('ops.touch');

    expect(array_map(static fn (object $stage): string => $stage->phase->value.' '.$stage->id, $pipeline->stages))->toBe([
        'authorize ops.authorize',
        'reauthorize ops.reauthorize',
        'persist ops.persist',
        'record core.record-outbox',
        'after_commit core.dispatch-events',
    ])->and(array_filter(app(RuntimeDefinitions::class)->plugins->operationOwners, static fn (string $owner): bool => $owner === 'test.ops'))->toBe(['ops.touch' => 'test.ops']);
    $this->artisan('chatom:pipelines ops.touch')->assertExitCode(0);
});

it('writes the row, one outbox event and a created receipt', function (): void {
    $result = runTouch(new TouchCommand('a', clientKey: 'key-1'));

    expect($result->outcome)->toBe(ReceiptCode::Created)
        ->and($result->changed())->toBeTrue()
        ->and($result->fact(Touched::class)?->id)->toBe($this->connection->table('ops_touches')->value('id'))
        ->and(touchState())->toBe(['rows' => 1, 'outbox' => 1, 'receipts' => 1])
        ->and($this->connection->table($this->space->table('receipts'))->where('operation', 'ops.touch')->value('resource_type'))->toBe('ops_touch');
});

it('replays a retry with the same client key without a second write', function (): void {
    $first = runTouch(new TouchCommand('a', clientKey: 'key-1'));
    $retry = runTouch(new TouchCommand('a', clientKey: 'key-1'));

    expect($retry->outcome)->toBe(ReceiptCode::Replayed)
        ->and($retry->replayed())->toBeTrue()
        ->and($retry->fact(Touched::class)?->id)->toBe($first->fact(Touched::class)?->id)
        ->and(touchState())->toBe(['rows' => 1, 'outbox' => 1, 'receipts' => 1]);
});

it('rolls the write and the outbox back when Persist throws', function (): void {
    expect(fn () => runTouch(new TouchCommand('b', clientKey: 'key-2', failAfterWrite: true)))
        ->toThrow(RuntimeException::class, 'Touch failed after the write.')
        ->and(touchState()['rows'])->toBe(0)
        ->and(touchState()['outbox'])->toBe(0);
});

it('writes nothing when the plugin authorize stage refuses', function (): void {
    expect(fn () => runTouch(new TouchCommand('c', clientKey: 'key-3'), actor: 'intruder'))
        ->toThrow(RuntimeException::class, 'Not allowed to touch.')
        ->and(touchState())->toBe(['rows' => 0, 'outbox' => 0, 'receipts' => 0]);
});

it('runs only plugin operations with their declared command class', function (): void {
    expect(fn () => app(Operations::class)->run('message.send', SpaceId::from('ops'), ActorRef::of('user', '1'), new TouchCommand('x')))
        ->toThrow(InvalidArgumentException::class, 'not an operation of an enabled plugin')
        ->and(fn () => app(Operations::class)->run('ops.touch', SpaceId::from('ops'), ActorRef::of('user', '1'), new stdClass))
        ->toThrow(InvalidArgumentException::class, 'expects a');
});

it('requires an authorize stage, a reauthorize stage and exactly one persist stage of the owning plugin', function (): void {
    $persist = StageDefinition::make('ops.persist')->for('ops.touch')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistTouch::class);
    $compile = static fn (array $stages, array $owners): mixed => (new PipelineCompiler)->compile(
        operations: [...CoreOperations::definitions(), OperationChain::forPlugin('ops.touch', 'test.ops', null)],
        contributed: $stages,
        capabilities: [],
        stageOwners: $owners,
    );

    $authorize = StageDefinition::make('ops.authorize')->for('ops.touch')->in(Phase::Authorize)->handledBy(PersistTouch::class);
    $reauthorize = StageDefinition::make('ops.reauthorize')->for('ops.touch')->in(Phase::Reauthorize)->handledBy(PersistTouch::class);
    $owners = ['ops.persist' => 'test.ops', 'ops.authorize' => 'test.ops', 'ops.reauthorize' => 'test.ops'];

    expect(fn () => $compile([$persist, $reauthorize], $owners))
        ->toThrow(InvalidPipelineException::class, 'ops.touch: PIPELINE_UNAUTHORIZED_OPERATION')
        ->and(fn () => $compile([$persist, $authorize, $reauthorize], ['ops.authorize' => 'test.other'] + $owners))
        ->toThrow(InvalidPipelineException::class, 'ops.touch: PIPELINE_UNAUTHORIZED_OPERATION')
        ->and(fn () => $compile([$persist, $authorize->onlyFor(space: 'site'), $reauthorize], $owners))
        ->toThrow(InvalidPipelineException::class, 'ops.touch: PIPELINE_UNAUTHORIZED_OPERATION')
        ->and(fn () => $compile([$persist, $authorize], $owners))
        ->toThrow(InvalidPipelineException::class, 'ops.touch: PLUGIN_OPERATION_UNLOCKED')
        ->and(fn () => $compile([$persist, $authorize, $reauthorize], ['ops.reauthorize' => 'test.other'] + $owners))
        ->toThrow(InvalidPipelineException::class, 'ops.touch: PLUGIN_OPERATION_UNLOCKED')
        ->and(fn () => $compile([$persist, $authorize, $reauthorize->onlyFor(channelType: 'site')], $owners))
        ->toThrow(InvalidPipelineException::class, 'ops.touch: PLUGIN_OPERATION_UNLOCKED')
        ->and($compile([$persist, $authorize, $reauthorize], $owners)->get('ops.touch')->stages)->toHaveCount(5)
        ->and(fn () => $compile([$persist], ['ops.persist' => 'test.other']))
        ->toThrow(InvalidPipelineException::class, 'ops.persist: phase [persist] holds only the core write')
        ->and(fn () => $compile([StageDefinition::make('app.write')->for('message.send')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistTouch::class)], ['app.write' => 'test.ops']))
        ->toThrow(InvalidPipelineException::class, 'app.write: phase [persist] holds only the core write');
});
