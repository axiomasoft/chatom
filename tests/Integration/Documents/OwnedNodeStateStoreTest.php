<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReconciliation;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Messages\Internal\MessageExtensionResolver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortNodeStateStore;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);
beforeEach(function (): void {
    PortNodeStateStore::createTable();
    PortNodeStateStore::$reads = 0;
    PortNodeStateStore::$resultMode = 'valid';
});
afterEach(fn () => DB::getSchemaBuilder()->dropIfExists('p2_node_states'));

it('sends and edits multiple stateful node slugs sharing one owner store', function (): void {
    foreach (['fixture.counter', 'fixture.other'] as $slug) {
        bindExtensionFixture(NodeDefinition::make($slug)->stateStore(PortNodeStateStore::class, 'fixture'));
    }
    $channel = PortRows::channel();
    PortRows::seat($channel);
    $nodes = [];
    foreach (['fixture.counter', 'fixture.other', 'fixture.counter'] as $index => $slug) {
        $nodes[] = ['type' => 'extension', 'attrs' => ['ext' => $slug, 'instanceId' => 'node'.$index, 'version' => 1, 'fallbackText' => 'state', 'data' => ['count' => $index]]];
    }
    $messages = app(Messages::class);
    $sent = $messages->send(new SendMessage(
        channel: ChannelId::from($channel->getKey()), sender: PortRows::viewer(),
        content: MessageDocument::fromArray(['type' => 'doc', 'content' => $nodes]),
    ))->message;
    $states = static fn () => DB::table('p2_node_states')->where('message', $sent->id->value)->orderBy('instance')->get();
    expect($states()->pluck('slug')->all())->toBe(['fixture.counter', 'fixture.other', 'fixture.counter']);
    $messages->edit(new EditMessage(
        message: $sent->id, actor: PortRows::viewer(),
        content: MessageDocument::fromArray(['type' => 'doc', 'content' => [$nodes[1]]]), expectedRevision: 1,
    ));
    expect($states()->pluck('slug')->all())->toBe(['fixture.other']);
    $messages->edit(new EditMessage(message: $sent->id, actor: PortRows::viewer(), content: MessageDocument::fromPlainText('cleared'), expectedRevision: 2));
    expect($states())->toHaveCount(0);
});

it('reconciles complete empty retained sets with message and slug isolation and rollback', function (): void {
    $channel = PortRows::channel();
    $messages = [PortRows::message($channel), PortRows::message($channel)];
    $space = SpaceId::from('default');
    $id = ChannelId::from($channel->getKey());
    $store = new PortNodeStateStore;
    DB::transaction(function () use ($messages, $space, $id, $store): void {
        $scope = app(MessageReadLocks::class)->forTransaction($space, [$id]);
        foreach ($messages as $message) {
            foreach (['fixture.counter', 'fixture.other'] as $slug) {
                $store->persist(new NodeStateWrite(new NodeStateKey($space, MessageId::from($message->getKey()), $slug, 'same'), $id, 1, ['count' => 7], ReferencePolicy::Snapshot, null, null, $scope));
            }
        }
        $first = MessageId::from($messages[0]->getKey());
        $store->reconcile(new NodeStateReconciliation($space, $first, $id, ['fixture.counter', 'fixture.other'], [new NodeStateReference($first, 'fixture.other', 'same')], $scope));
        expect(DB::table('p2_node_states')->count())->toBe(3);
        $store->reconcile(new NodeStateReconciliation($space, $first, $id, ['fixture.counter', 'fixture.other'], [], $scope));
        expect(DB::table('p2_node_states')->count())->toBe(2)
            ->and($store->exists(new NodeStateKey($space, $first, 'fixture.other', 'same')))->toBeFalse();
        DB::beginTransaction();
        $store->reconcile(new NodeStateReconciliation($space, MessageId::from($messages[1]->getKey()), $id, ['fixture.counter', 'fixture.other'], [], $scope));
        expect(DB::table('p2_node_states')->count())->toBe(0);
        DB::rollBack();
        expect(DB::table('p2_node_states')->count())->toBe(2);
    });
});

it('batches child-state reads over composite message slug instance identities and retains plain and unknown-node fallback', function (): void {
    $channel = PortRows::channel();
    $messages = [PortRows::message($channel), PortRows::message($channel)];
    bindExtensionFixture(NodeDefinition::make('fixture.counter')->stateStore(PortNodeStateStore::class, 'fixture'));
    bindExtensionFixture(NodeDefinition::make('fixture.other')->stateStore(PortNodeStateStore::class, 'fixture'));
    $space = SpaceId::from('default');
    $id = ChannelId::from($channel->getKey());
    $store = new PortNodeStateStore;
    DB::transaction(function () use ($messages, $space, $id, $store): void {
        $scope = app(MessageReadLocks::class)->forTransaction($space, [$id]);
        foreach ($messages as $n => $message) {
            $content = ['schemaVersion' => 1, 'type' => 'doc', 'content' => [[
                'type' => 'extension', 'attrs' => ['ext' => 'fixture.counter', 'instanceId' => 'same', 'version' => 1, 'data' => ['label' => 'seed']],
            ]]];
            $message->update(['content' => $content]);
            $store->persist(new NodeStateWrite(new NodeStateKey($space, MessageId::from($message->getKey()), 'fixture.counter', 'same'), $id, 1, ['count' => $n + 1], ReferencePolicy::Snapshot, null, null, $scope));
        }
    });
    $resolver = app(MessageExtensionResolver::class);
    $resolved = $resolver->resolveMany($messages, 'default');
    expect(PortNodeStateStore::$reads)->toBe(1)
        ->and($resolved[$messages[0]->getKey()][0]->data)->toBe(['label' => 'seed', 'count' => 1])
        ->and($resolved[$messages[1]->getKey()][0]->data)->toBe(['label' => 'seed', 'count' => 2]);
    PortNodeStateStore::$reads = 0;
    $plain = PortRows::message($channel);
    $resolver->resolveMany([$plain], 'default');
    expect(PortNodeStateStore::$reads)->toBe(0);
    $future = $messages[0]->content;
    $future['content'][0]['attrs']['version'] = 99;
    $messages[0]->setAttribute('content', $future);
    $resolver->resolveMany([$messages[0]], 'default');
    expect(PortNodeStateStore::$reads)->toBe(0);
    $messages[0]->refresh();
    foreach (['duplicate', 'foreign'] as $mode) {
        PortNodeStateStore::$resultMode = $mode;
        expect(fn () => $resolver->resolveMany([$messages[0]], 'default'))->toThrow(LogicException::class, 'duplicate or foreign');
    }
    PortNodeStateStore::$resultMode = 'valid';
    PortNodeStateStore::$reads = 0;
    $page = [];
    for ($n = 0; $n < 100; $n++) {
        $copy = clone $messages[0];
        $copy->setAttribute('id', (string) Str::uuid());
        $nodes = [];
        for ($instance = 0; $instance < 6; $instance++) {
            $nodes[] = ['type' => 'extension', 'attrs' => ['ext' => 'fixture.counter', 'instanceId' => 'item'.$instance, 'version' => 1, 'data' => []]];
        }
        $copy->setAttribute('content', ['schemaVersion' => 1, 'type' => 'doc', 'content' => $nodes]);
        $page[] = $copy;
    }
    $resolver->resolveMany($page, 'default');
    expect(PortNodeStateStore::$reads)->toBe(2);
});

it('uses live current owner reads and rejects stale scope authority before owner SQL', function (): void {
    $channel = PortRows::channel();
    $message = PortRows::message($channel);
    $space = SpaceId::from('default');
    $id = ChannelId::from($channel->getKey());
    $store = new PortNodeStateStore;
    $reference = new NodeStateReference(MessageId::from($message->getKey()), 'fixture.counter', 'one');
    DB::beginTransaction();
    $scope = app(MessageReadLocks::class)->forTransaction($space, [$id]);
    $store->persist(new NodeStateWrite(new NodeStateKey($space, $reference->message, $reference->nodeSlug, $reference->instanceId), $id, 1, ['count' => 2], ReferencePolicy::Snapshot, null, null, $scope));
    $batch = new NodeStateReadBatch($space, [$reference], MessageReadConsistency::CurrentLocked, $scope);
    expect($store->readMany($batch)[0]->data)->toBe(['count' => 2]);
    DB::commit();
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(fn () => $store->readMany($batch))->toThrow(LogicException::class, 'Stale');
    expect(DB::getQueryLog())->toBe([]);
});

it('reads an owner commit after an old server snapshot under a newly acquired channel scope', function (): void {
    $channel = PortRows::channel();
    $message = PortRows::message($channel);
    $space = SpaceId::from('default');
    $id = ChannelId::from($channel->getKey());
    $store = new PortNodeStateStore;
    $reference = new NodeStateReference(MessageId::from($message->getKey()), 'fixture.counter', 'one');
    DB::transaction(function () use ($store, $space, $id, $reference): void {
        $scope = app(MessageReadLocks::class)->forTransaction($space, [$id]);
        $store->persist(new NodeStateWrite(new NodeStateKey($space, $reference->message, $reference->nodeSlug, $reference->instanceId), $id, 1, ['count' => 1], ReferencePolicy::Snapshot, null, null, $scope));
    });
    DB::beginTransaction();
    expect($store->readMany(new NodeStateReadBatch($space, [$reference]))[0]->data)->toBe(['count' => 1]);

    if (DB::getDriverName() === 'sqlite') {
        DB::table('p2_node_states')->update(['data' => '{"count":2}']);
    } else {
        config(['database.connections.p2_owner_concurrent' => config('database.connections.'.DB::getDefaultConnection())]);
        DB::connection('p2_owner_concurrent')->table('p2_node_states')->update(['data' => '{"count":2}']);
        DB::disconnect('p2_owner_concurrent');
    }
    $scope = app(MessageReadLocks::class)->forTransaction($space, [$id]);
    $batch = new NodeStateReadBatch($space, [$reference], MessageReadConsistency::CurrentLocked, $scope);
    expect($store->readMany($batch)[0]->data)->toBe(['count' => 2]);
    DB::rollBack();
});
