<?php

declare(strict_types=1);

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Support\Facades\Schema;

/**
 * Proves the D13 space-aware mechanic: a CONCRETE per-space model (a thin
 * subclass of a Chatom\Models\* base that declares $chatomSpace) resolves its
 * table and key strategy through the SpaceRegistry instead of the shared
 * default-space config — without a runtime $table footgun.
 *
 * A prefixed space ('demo' -> demo_chat_*) is registered into the container
 * registry and its tables are built via SchemaFixtures; the per-space models
 * then read/write that prefixed schema. RefreshDatabase is intentionally absent:
 * the space tables are created directly so they coexist with the shipped
 * chatom_* schema and prove physical isolation between spaces.
 */
beforeEach(function (): void {
    $this->space = (new Space)->id('demo')->tablePrefix('demo_chat');

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, $this->space);
    $this->space = $registry->get($this->space->getId());
    app()->instance(SpaceRegistry::class, $registry);

    (new SchemaFixtures)->migrate($this->space);
});

afterEach(function (): void {
    spaceRegistryFixture(app(SpaceRegistry::class), $this->space);
    (new SchemaFixtures)->rollback($this->space);
});

it('resolves getTable() through the space for a per-space model', function (): void {
    expect((new DemoChannel)->getTable())->toBe('demo_chat_channels')
        ->and((new DemoMessage)->getTable())->toBe('demo_chat_messages');
});

it('leaves the base default-space models on the shared schema', function (): void {
    // The base models do NOT use HasChatomSpace, so the registered demo definition
    // must not change where they write — physical isolation between spaces.
    $channel = app(StorageSettings::class)->model('channel');
    $message = app(StorageSettings::class)->model('message');

    expect((new $channel)->getTable())->toBe('chatom_channels')
        ->and((new $message)->getTable())->toBe('chatom_messages');
});

it('persists a per-space model into the prefixed table', function (): void {
    $channel = DemoChannel::query()->create([
        'type' => 'group',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ]);

    expect($channel->getKey())->toBeString()->not->toBeEmpty()
        ->and(Schema::hasTable('demo_chat_channels'))->toBeTrue();

    $message = DemoMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'type' => MessageType::Regular,
        'status' => 'sent',
    ]);

    // The row physically lives in the prefixed table, queried via the per-space
    // model — the binding the registry resolved is real, not just a string.
    expect(DemoMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(DemoMessage::query()->getQuery()->from)->toBe('demo_chat_messages');
});

it('follows an explicit per-space id strategy regardless of the global default', function (): void {
    ChatomConfig::set('chatom.ids.default', 'bigint');

    $space = (new Space)->id('ulidspace')->tablePrefix('ulidspace_chat')->idStrategy('ulid');

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, $space);
    $space = $registry->get($space->getId());
    app()->instance(SpaceRegistry::class, $registry);

    expect((new UlidSpaceChannel)->getKeyType())->toBe('string')
        ->and((new UlidSpaceChannel)->getIncrementing())->toBeFalse();
});

/**
 * Thin per-space models for the test, exactly what chatom:make-space scaffolds:
 * a base-model subclass with HasChatomSpace plus the space and entity it belongs
 * to. getTable() and the key strategy resolve through the registry.
 */
