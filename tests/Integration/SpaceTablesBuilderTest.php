<?php

declare(strict_types=1);

use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Support\Facades\Schema;

/**
 * Drives SpaceTablesBuilder against a real SQLite (in-memory) build through a
 * dedicated, uniquely-prefixed space (space_probe_*). These are NON-standard
 * prefixed tables outside the default-space schema, so RefreshDatabase does NOT
 * own them — every test drops the full space set by hand afterwards (mirroring
 * IdStrategySchemaTest) so a random run order can never see a leftover table.
 */
$prefix = 'space_probe';

$entities = [
    'channels',
    'members',
    'messages',
    'reactions',
    'attachments',
    'pins',
    'mentions',
    'receipts',
];

afterEach(function () use ($prefix, $entities): void {
    // Reverse dependency order, guarded, independent of any feature flags so a
    // partially-built space from a failing test is still fully torn down.
    foreach (array_reverse($entities) as $entity) {
        Schema::dropIfExists("{$prefix}_{$entity}");
    }

    Schema::dropIfExists("{$prefix}_webhook_deliveries");
    Schema::dropIfExists("{$prefix}_webhook_endpoints");
    Schema::dropIfExists("{$prefix}_outbox");
});

it('creates every prefixed per-space table for a members space', function (string $entity) use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasTable("{$prefix}_{$entity}"))->toBeTrue();
})->with([
    'channels',
    'members',
    'messages',
    'reactions',
    'pins',
    'mentions',
    'receipts',
]);

it('omits the members table when members are disabled', function () use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix)->withoutMembers();

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasTable("{$prefix}_members"))->toBeFalse()
        ->and(Schema::hasTable("{$prefix}_channels"))->toBeTrue()
        ->and(Schema::hasTable("{$prefix}_messages"))->toBeTrue();
});

it('omits the pins table when the pins feature is off', function () use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix)->feature('pins', false);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasTable("{$prefix}_pins"))->toBeFalse()
        ->and(Schema::hasTable("{$prefix}_channels"))->toBeTrue()
        ->and(Schema::hasTable("{$prefix}_messages"))->toBeTrue();
});

it('omits the reactions table when the reactions feature is off', function () use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix)->feature('reactions', false);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasTable("{$prefix}_reactions"))->toBeFalse()
        ->and(Schema::hasTable("{$prefix}_channels"))->toBeTrue()
        ->and(Schema::hasTable("{$prefix}_messages"))->toBeTrue();
});

it('omits the attachments table when the attachments feature is off', function () use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix)->feature('attachments', false);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasTable("{$prefix}_attachments"))->toBeFalse()
        ->and(Schema::hasTable("{$prefix}_channels"))->toBeTrue()
        ->and(Schema::hasTable("{$prefix}_messages"))->toBeTrue();
});

it('carries the space discriminator on the prefixed channels and messages tables', function (string $entity) use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasColumn("{$prefix}_{$entity}", 'space'))->toBeTrue();
})->with([
    'channels',
    'messages',
]);

it('builds the prefixed messages table with its key columns', function () use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasColumns("{$prefix}_messages", [
        'space',
        'channel_id',
        'sender_id',
        'reply_to_id',
        'client_message_id',
        'reaction_summary',
    ]))->toBeTrue();
});

it('adds extra_data when the space has the extra_data feature enabled', function () use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix);

    expect($space->featureEnabled('extra_data'))->toBeTrue();

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasColumn("{$prefix}_channels", 'extra_data'))->toBeTrue()
        ->and(Schema::hasColumn("{$prefix}_messages", 'extra_data'))->toBeTrue();
});

it('omits extra_data when the space disables the extra_data feature', function () use ($prefix): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix)->feature('extra_data', false);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    expect(Schema::hasColumn("{$prefix}_channels", 'extra_data'))->toBeFalse()
        ->and(Schema::hasColumn("{$prefix}_messages", 'extra_data'))->toBeFalse();
});

it('drops every prefixed table via dropAll', function () use ($prefix, $entities): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix)->feature('attachments', true);

    $builder = new SpaceTablesBuilder;
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    $builder->createAll($space);

    // Sanity: the full set is present before the drop.
    foreach ($entities as $entity) {
        expect(Schema::hasTable("{$prefix}_{$entity}"))->toBeTrue();
    }

    $builder->dropAll($space);

    foreach ($entities as $entity) {
        expect(Schema::hasTable("{$prefix}_{$entity}"))->toBeFalse();
    }
});

it('builds the full prefixed schema under the ulid id strategy', function () use ($prefix, $entities): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix)->idStrategy('ulid')->feature('attachments', true);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    foreach ($entities as $entity) {
        expect(Schema::hasTable("{$prefix}_{$entity}"))->toBeTrue("missing {$prefix}_{$entity} under ulid");
    }

    // The key column resolves to a string type for ulid keys.
    expect(Schema::getColumnType("{$prefix}_channels", 'id'))
        ->toBe(TestDatabaseGuard::isPostgresProfile() ? 'bpchar' : 'varchar');
});

it('builds the full prefixed schema under the bigint id strategy with integer keys', function () use ($prefix, $entities): void {
    $space = (new Space)->id('probe')->tablePrefix($prefix)->idStrategy('bigint')->feature('attachments', true);

    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    foreach ($entities as $entity) {
        expect(Schema::hasTable("{$prefix}_{$entity}"))->toBeTrue("missing {$prefix}_{$entity} under bigint");
    }

    // The bigint strategy uses $table->id(), an unsigned-bigint primary key.
    expect(Schema::getColumnType("{$prefix}_channels", 'id'))
        ->toBe(TestDatabaseGuard::isPostgresProfile() ? 'int8' : 'integer')
        ->and(Schema::hasColumn("{$prefix}_messages", 'channel_id'))->toBeTrue();
});
