<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReconciliation;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Data\NodeStateSnapshot;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortNodeStateStore;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Fixtures\Composition\PortStatePlugin;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(DatabaseMigrations::class);

beforeEach(fn () => PortNodeStateStore::createTable());
afterEach(fn () => DB::getSchemaBuilder()->dropIfExists('p2_node_states'));

it('pins the four method implement ABI and constructor field order', function (): void {
    $methods = (new ReflectionClass(NodeStateStore::class))->getMethods();
    expect(array_map(fn ($method) => $method->name, $methods))->toBe(['persist', 'reconcile', 'exists', 'readMany']);
    $expected = [
        NodeStateKey::class => ['space', 'message', 'nodeSlug', 'instanceId'],
        NodeStateWrite::class => ['key', 'channel', 'version', 'data', 'reference', 'sourceType', 'sourceId', 'locks'],
        NodeStateReconciliation::class => ['space', 'message', 'channel', 'nodeSlugs', 'retained', 'locks'],
        NodeActionContext::class => ['key', 'actor', 'message', 'state', 'actionId', 'value', 'locks'],
    ];
    foreach ($expected as $class => $fields) {
        expect(array_map(fn ($param) => $param->name, (new ReflectionClass($class))->getConstructor()->getParameters()))->toBe($fields);
    }
    $signatures = [
        'persist' => [NodeStateWrite::class, 'void'],
        'reconcile' => [NodeStateReconciliation::class, 'void'],
        'exists' => [NodeStateKey::class, 'bool'],
        'readMany' => [NodeStateReadBatch::class, 'array'],
    ];
    foreach ($methods as $method) {
        expect($method->getNumberOfParameters())->toBe(1)
            ->and([(string) $method->getParameters()[0]->getType(), (string) $method->getReturnType()])->toBe($signatures[$method->name]);
    }
});

it('compiles the additive owner store and rejects simultaneous store and legacy model declarations', function (): void {
    $plugin = PortStatePlugin::class;
    $plugin::$definition = NodeDefinition::make('fixture.counter')->stateStore(PortNodeStateStore::class, 'fixture');
    $graph = (new PluginGraphCompiler)->compile([$plugin], [], 'fixture');
    expect($graph->nodes['fixture.counter']->stateStore)->toBe(PortNodeStateStore::class)
        ->and($graph->nodes['fixture.counter']->stateModel)->toBeNull();
    $plugin::$definition = new NodeDefinition(
        'fixture.counter', storage: NodeStorage::ChildState,
        stateModel: Message::class, schemaComponent: 'fixture', stateStore: PortNodeStateStore::class,
    );
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin], [], 'fixture'))
        ->toThrow(InvalidPluginGraphException::class, 'exactly one stateStore or legacy stateModel');
});

it('bounds read batches, detaches JSON references and rejects foreign owner keys', function (): void {
    $space = SpaceId::from('default');
    $ref = new NodeStateReference(MessageId::from('message'), 'fixture.counter', 'one');
    $value = 1;
    $data = ['count' => &$value];
    $snapshot = new NodeStateSnapshot($ref, 1, $data);
    $value = 2;
    expect($snapshot->data)->toBe(['count' => 1])
        ->and(fn () => new NodeStateSnapshot($ref, 1, ['invalid' => INF]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new NodeStateSnapshot($ref, 1, ["\xff" => 1]))->toThrow(InvalidArgumentException::class)
        ->and((new NodeStateReadBatch($space, [$ref, $ref]))->references)->toHaveCount(1)
        ->and(fn () => new NodeStateReadBatch($space, array_fill(0, 501, $ref)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new PortNodeStateStore)->exists(new NodeStateKey($space, $ref->message, 'foreign.counter', 'one')))->toThrow(LogicException::class);
});

it('seeds each source policy and preserves accumulated data on repeated edits', function (ReferencePolicy $policy): void {
    $channel = PortRows::channel();
    $message = PortRows::message($channel);
    DB::transaction(function () use ($channel, $message, $policy): void {
        $space = SpaceId::from('default');
        $id = ChannelId::from($channel->getKey());
        $locks = app(MessageReadLocks::class)->forTransaction($space, [$id]);
        $key = new NodeStateKey($space, MessageId::from($message->getKey()), 'fixture.counter', 'one');
        $store = new PortNodeStateStore;
        $write = new NodeStateWrite($key, $id, 1, ['count' => 1], $policy, 'article', '42', $locks);
        $store->persist($write);
        $row = DB::table('p2_node_states')->first();
        expect(json_decode($row->data, true))->toBe($policy === ReferencePolicy::Reference ? [] : ['count' => 1])
            ->and($row->source_type)->toBe($policy === ReferencePolicy::Snapshot ? null : 'article')
            ->and($row->source_id)->toBe($policy === ReferencePolicy::Snapshot ? null : '42');
        DB::table('p2_node_states')->update(['data' => '{"count":9}']);
        $store->persist($write);
        $store->persist(new NodeStateWrite($key, $id, 2, ['count' => 0], $policy, 'document', '43', $locks));
        $state = $store->readMany(new NodeStateReadBatch($space, [new NodeStateReference($key->message, $key->nodeSlug, $key->instanceId)]));
        expect($state[0]->data)->toBe(['count' => 9])->and($state[0]->version)->toBe(2);
    });
})->with(ReferencePolicy::cases());

it('accepts unchanged stored legacy source types and rejects new invalid ones without rewriting data', function (): void {
    $channel = PortRows::channel();
    $message = PortRows::message($channel);
    DB::transaction(function () use ($channel, $message): void {
        $space = SpaceId::from('default');
        $id = ChannelId::from($channel->getKey());
        $scope = app(MessageReadLocks::class)->forTransaction($space, [$id]);
        $key = new NodeStateKey($space, MessageId::from($message->getKey()), 'fixture.counter', 'one');
        $store = new PortNodeStateStore;
        $store->persist(new NodeStateWrite($key, $id, 1, [], ReferencePolicy::Both, 'article', '1', $scope));
        DB::table('p2_node_states')->update(['source_type' => 'Legacy\\Article']);
        $store->persist(new NodeStateWrite($key, $id, 1, [], ReferencePolicy::Both, 'Legacy\\Article', '1', $scope));
        expect(fn () => $store->persist(new NodeStateWrite($key, $id, 1, [], ReferencePolicy::Both, 'Other\\Article', '2', $scope)))
            ->toThrow(ValidationException::class);
        expect(DB::table('p2_node_states')->value('source_type'))->toBe('Legacy\\Article');
    });
});

it('retains exact JSON action value types and rejects mismatched state identities', function (): void {
    $channel = PortRows::channel();
    $message = PortRows::message($channel);
    DB::transaction(function () use ($channel, $message): void {
        $space = SpaceId::from('default');
        $scope = app(MessageReadLocks::class)->forTransaction($space, [ChannelId::from($channel->getKey())]);
        $snapshot = app(MessageSnapshotReader::class)->find($space, MessageId::from($message->getKey()));
        $key = new NodeStateKey($space, $snapshot->id, 'fixture.counter', 'one');
        $state = new NodeStateSnapshot(new NodeStateReference($snapshot->id, 'fixture.counter', 'one'), 1, []);
        foreach ([null, true, false, 1, 1.5, '1', ['one', 'two'], ['option' => true]] as $value) {
            expect((new NodeActionContext($key, PortRows::viewer(), $snapshot, $state, 'vote', $value, $scope))->value)->toBe($value);
        }
        $wrong = new NodeStateSnapshot(new NodeStateReference($snapshot->id, 'fixture.counter', 'other'), 1, []);
        expect(fn () => new NodeActionContext($key, PortRows::viewer(), $snapshot, $wrong, 'vote', [], $scope))->toThrow(InvalidArgumentException::class)
            ->and(fn () => new NodeActionContext($key, PortRows::viewer(), $snapshot, $state, 'vote', new stdClass, $scope))->toThrow(InvalidArgumentException::class);
    });
});
