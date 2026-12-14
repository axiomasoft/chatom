<?php

declare(strict_types=1);

namespace Chatom\Tests\Integration\Outbox\DeliveryLedger;

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Exceptions\DeliveryIntentConflict;
use Chatom\Outbox\Internal\DeliveryProgress;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Schema\Internal\Steps\V1;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use RuntimeException;
use stdClass;

uses(RefreshDatabase::class);

final class LedgerHandler implements DeliveryHandler
{
    public function __construct(string $runtimeCredential)
    {
        throw new LogicException('Staging must not resolve a handler or its secrets.');
    }

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        return DeliveryResult::succeeded();
    }
}

final class LedgerConsumer implements OutboxConsumer
{
    public static bool $fail = false;

    public function key(): string
    {
        return 'test.delivery';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if ($record->event !== 'test.accepted') {
            return false;
        }
        for ($destination = 1; $destination <= 3; $destination++) {
            if (self::$fail && $destination === 2) {
                throw new RuntimeException('fanout fault after first destination');
            }
            app(DeliveryWriter::class)->stage($space->spaceId(), DeliverySource::event($record->eventId), 'test.delivery.send', 'destination-'.$destination, ledgerPayload());
        }

        return true;
    }
}

final class LedgerPlugin implements ChatomExtension, ExtensionPlugin
{
    public static int $version = 1;

    public static int $maxAttempts = 12;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.delivery');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->delivery(new DeliveryDefinition('test.delivery.send', LedgerHandler::class, self::$version, array_values(array_unique([1, self::$version])), maxAttempts: self::$maxAttempts))
            ->outboxConsumerDefinition(new OutboxConsumerDefinition('test.delivery', LedgerConsumer::class));
    }
}

function ledgerPayload(array $data = []): array
{
    return ['version' => 1, 'destination_revision' => 'endpoint-v1', 'audience_policy' => 'private-channel-v1', 'data' => $data];
}

function ledgerTable(?SpaceId $space = null): Builder
{
    $space ??= SpaceId::from('default');

    return app(SpaceTransactions::class)->connection($space)->table(app(SpaceRegistry::class)->get($space->value)->table('outbox_deliveries'));
}

function ledgerIsolatedSpace(string $strategy = 'bigint'): Space
{
    IsolatedSpaceDatabase::register('delivery_alpha');
    $alpha = (new Space)->id('alpha')->idStrategy($strategy)->tablePrefix('alpha_chat')->connection('delivery_alpha')
        ->channelType('messaging')->features(['attachments' => false])
        ->models(['channel' => AlphaChannel::class, 'member' => AlphaMember::class, 'message' => AlphaMessage::class]);
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $alpha)->get('alpha');
    (new SchemaFixtures)->migrate($space);

    return $space;
}

beforeEach(function (): void {
    LedgerConsumer::$fail = false;
    LedgerPlugin::$version = 1;
    LedgerPlugin::$maxAttempts = 12;
    ChatomConfig::resetFixtures(app());
    Plugins::add(app(), LedgerPlugin::class);
    $this->ledgerSpaces = app(SpaceRegistry::class);
});

afterEach(function (): void {
    app()->instance(SpaceRegistry::class, $this->ledgerSpaces);
    IsolatedSpaceDatabase::tearDown();
});

it('adds the delivery ledger without replacing historical schema identities', function (): void {
    $component = new CoreSchemaComponent;

    expect($component->tables())->toContain('outbox', 'outbox_deliveries')
        ->and(array_keys($component->steps()))->toContain(
            '2026_10_01_000009_create_outbox',
            '2026_10_24_000001_create_outbox_deliveries',
        );
    $historical = [
        '2026_10_01_000001_create_space_state' => V1\CreateSpaceState::class,
        '2026_10_01_000002_create_channels' => V1\CreateChannels::class,
        '2026_10_01_000003_create_members' => V1\CreateMembers::class,
        '2026_10_01_000004_create_messages' => V1\CreateMessages::class,
        '2026_10_01_000005_create_reactions' => V1\CreateReactions::class,
        '2026_10_01_000006_create_pins' => V1\CreatePins::class,
        '2026_10_01_000007_create_mentions' => V1\CreateMentions::class,
        '2026_10_01_000008_create_receipts' => V1\CreateReceipts::class,
        '2026_10_01_000009_create_outbox' => V1\CreateOutbox::class,
    ];
    expect(array_slice($component->steps(), 0, 9))->toBe($historical)
        ->and(array_keys($component::DELIVERY_STEP_RESERVATIONS))->toBe([
            '2026_10_24_000001_create_outbox_deliveries',
            '2026_10_24_000010_create_agent_reply_slots',
            '2026_10_24_000011_create_agent_reply_changes',
            '2026_10_24_000020_add_notification_join_position',
        ])
        ->and(array_intersect(array_keys($component->steps()), array_keys($component::DELIVERY_STEP_RESERVATIONS)))->toHaveCount(4);
});

it('creates nullable progress and cancellation fields with independent immutable payload and exact identity indexes', function (): void {
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));
    $schema = $connection->getSchemaBuilder();
    $table = app(SpaceRegistry::class)->get('default')->table('outbox_deliveries');
    $columns = array_column($schema->getColumns($table), null, 'name');
    foreach (['progress', 'cancel_requested_at', 'cancel_reason', 'lease_token', 'leased_until', 'source_event_id'] as $nullable) {
        expect($columns[$nullable]['nullable'])->toBeTrue();
    }
    foreach (['payload', 'scope', 'content_hash', 'handler_version', 'delivery_id', 'source_kind', 'source_id', 'originating_space'] as $required) {
        expect($columns[$required]['nullable'])->toBeFalse();
    }
    $indexes = $schema->getIndexes($table);
    expect(array_values(array_filter($indexes, fn (array $index): bool => $index['unique'] && $index['columns'] === ['source_kind', 'source_id', 'consumer_key', 'destination_key'])))->toHaveCount(1);
    foreach ([['status', 'available_at', 'id'], ['status', 'leased_until', 'id'], ['source_kind', 'source_id']] as $columns) {
        expect(array_filter($indexes, fn (array $index): bool => $index['columns'] === $columns))->not->toBeEmpty();
    }
});

it('upgrades a historical schema prefix and resumes without changing old tables or event rows', function (): void {
    $space = ledgerIsolatedSpace();
    $connection = app(SpaceTransactions::class)->connection($space->spaceId());
    $runner = new SchemaStepRunner(app(CompiledSchema::class), app('db'));
    foreach ([
        '2026_10_24_000020_add_notification_join_position',
        '2026_10_24_000011_create_agent_reply_changes',
        '2026_10_24_000010_create_agent_reply_slots',
        '2026_10_24_000001_create_outbox_deliveries',
    ] as $step) {
        $runner->down($space->getId(), 'core', $step);
        $planned = app(CompiledSchema::class)->find($space->getId(), 'core', $step);
        $connection->table('migrations')->where('migration', $planned->migration)->delete();
    }
    app(OutboxWriter::class)->stage($space, 'test.historical', 'old-event', ['immutable' => 'old-body']);
    $oldRow = (array) $connection->table($space->table('outbox'))->first();
    $oldColumns = $connection->getSchemaBuilder()->getColumns($space->table('outbox'));
    expect($connection->getSchemaBuilder()->hasTable($space->table('outbox_deliveries')))->toBeFalse();
    (new SchemaFixtures)->migrate($space);
    expect($connection->getSchemaBuilder()->hasTable($space->table('outbox_deliveries')))->toBeTrue()
        ->and((array) $connection->table($space->table('outbox'))->first())->toBe($oldRow)
        ->and($connection->getSchemaBuilder()->getColumns($space->table('outbox')))->toBe($oldColumns);
    (new SchemaFixtures)->migrate($space);
    expect($connection->table($space->table('outbox'))->count())->toBe(1)
        ->and($connection->table($space->table('outbox_deliveries'))->where('consumer_key', 'like', 'core.push%')->count())->toBe(0);
});

it('retains event provenance and stages nonoperation audit without fabricating an event', function (): void {
    $writer = app(DeliveryWriter::class);
    $space = SpaceId::from('default');
    app(OutboxWriter::class)->stage(app(SpaceRegistry::class)->get('default'), 'test.source', 'source-1', ['fact' => 'original']);
    $event = $writer->stage($space, DeliverySource::event('source-1'), 'test.delivery.send', 'endpoint', ledgerPayload());
    $audit = $writer->stage($space, DeliverySource::audit('source-1'), 'test.delivery.send', 'endpoint', ledgerPayload());
    expect($event->value)->not->toBe($audit->value)
        ->and(ledgerTable()->where('source_kind', 'event')->value('source_event_id'))->toBe('source-1')
        ->and(ledgerTable()->where('source_kind', 'audit')->value('source_event_id'))->toBeNull()
        ->and(ledgerTable()->whereNull('progress')->count())->toBe(2)
        ->and(app(SpaceTransactions::class)->connection($space)->table('chatom_outbox')->count())->toBe(1);
    ConformanceProofControl::verify('tests/Integration/Outbox/DeliveryLedgerContractTest.php::retains event provenance and stages nonoperation audit without fabricating an event', 'outbox-delivery-ledger/v1', ['distinct_delivery_ids' => $event->value !== $audit->value,
        'event_source_event_id' => ledgerTable()->where('source_kind', 'event')->value('source_event_id'),
        'audit_source_event_id' => ledgerTable()->where('source_kind', 'audit')->value('source_event_id'),
        'rows_without_progress' => ledgerTable()->whereNull('progress')->count(), 'outbox_events' => app(SpaceTransactions::class)->connection($space)->table('chatom_outbox')->count(),
        'outcome' => ledgerTable()->where('source_kind', 'audit')->value('source_event_id') === null ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('deduplicates equal canonical content and rejects changed payload scope or version under the same identity', function (): void {
    $writer = app(DeliveryWriter::class);
    $source = DeliverySource::event('dedup');
    $space = SpaceId::from('default');
    $id = $writer->stage($space, $source, 'test.delivery.send', 'endpoint', ledgerPayload(['a' => 1, 'b' => 2]));
    $again = $writer->stage($space, $source, 'test.delivery.send', 'endpoint', ledgerPayload(['b' => 2, 'a' => 1]));
    expect($again)->toEqual($id)->and(ledgerTable()->count())->toBe(1)
        ->and(fn () => $writer->stage($space, $source, 'test.delivery.send', 'endpoint', ledgerPayload(['a' => 99])))->toThrow(DeliveryIntentConflict::class)
        ->and(fn () => $writer->stage($space, $source, 'test.delivery.send', 'endpoint', [...ledgerPayload(['a' => 1, 'b' => 2]), 'destination_revision' => 'endpoint-v2']))->toThrow(DeliveryIntentConflict::class)
        ->and(fn () => $writer->stage($space, $source, 'test.delivery.send', 'endpoint', [...ledgerPayload(), 'version' => 2]))->toThrow(InvalidArgumentException::class);
    // Duplicate handling must leave PostgreSQL's outer transaction usable.
    $writer->stage($space, DeliverySource::audit('next'), 'test.delivery.send', 'endpoint', ledgerPayload());
    expect(ledgerTable()->count())->toBe(2);
});

it('rolls back an event and partial fanout then reports true only with all durable rows', function (): void {
    $space = app(SpaceRegistry::class)->get('default');
    $transactions = app(SpaceTransactions::class);
    $proofObservations = [];
    LedgerConsumer::$fail = true;
    expect(ConformanceProofControl::observeException(fn () => $transactions->run($space->spaceId(), fn () => app(OutboxWriter::class)->stage($space, 'test.accepted', 'fanout', [])), $proofObservations, 'partial_fanout'))
        ->toThrow(RuntimeException::class, 'fanout fault');
    $rolledBack = ['deliveries' => ledgerTable()->count(), 'event_exists' => $transactions->connection($space->spaceId())->table($space->table('outbox'))->where('event_id', 'fanout')->exists()];
    expect(ledgerTable()->count())->toBe(0)
        ->and($transactions->connection($space->spaceId())->table($space->table('outbox'))->where('event_id', 'fanout')->exists())->toBeFalse();
    LedgerConsumer::$fail = false;
    $result = $transactions->run($space->spaceId(), fn () => app(OutboxWriter::class)->stage($space, 'test.accepted', 'fanout', []));
    $committed = ['status' => $result->status, 'has_test_delivery_consumer' => in_array('test.delivery', $result->consumers, true), 'deliveries' => ledgerTable()->count()];
    expect($result->status)->toBe('fanned')->and($result->consumers)->toContain('test.delivery')
        ->and(ledgerTable()->count())->toBe(3);
    ConformanceProofControl::verify('tests/Integration/Outbox/DeliveryLedgerContractTest.php::rolls back an event and partial fanout then reports true only with all durable rows', 'outbox-delivery-ledger/v1', ['partial_fanout' => $proofObservations['partial_fanout'], 'rolled_back' => $rolledBack, 'committed' => $committed,
        'outcome' => $committed['deliveries'] === 3 && $rolledBack['deliveries'] === 0 ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('requires the exact space connection transaction and preserves key strategies', function (string $strategy): void {
    $proofObservations = [];
    $alpha = ledgerIsolatedSpace($strategy);
    $writer = app(DeliveryWriter::class);
    // RefreshDatabase has a default connection transaction, but alpha has none.
    expect(ConformanceProofControl::observeException(fn () => $writer->stage($alpha->spaceId(), DeliverySource::audit('same-connection'), 'test.delivery.send', 'endpoint', ledgerPayload()), $proofObservations, 'attempt-1'))
        ->toThrow(LogicException::class, 'DELIVERY_TRANSACTION_REQUIRED');
    $id = app(SpaceTransactions::class)->run($alpha->spaceId(), fn () => $writer->stage($alpha->spaceId(), DeliverySource::audit('same-connection'), 'test.delivery.send', 'endpoint', ledgerPayload()));
    expect(ledgerTable($alpha->spaceId())->where('delivery_id', $id->value)->value('originating_space'))->toBe('alpha')
        ->and(ledgerTable()->count())->toBe(0);
    $key = ledgerTable($alpha->spaceId())->value('id');
    expect(match ($strategy) {
        'bigint' => is_numeric($key),
        'ulid' => strlen((string) $key) === 26,
        'uuid7' => strlen((string) $key) === 36,
    })->toBeTrue();
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/DeliveryLedgerContractTest.php::requires the exact space connection transaction and preserves key strategies', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with(['bigint', 'uuid7', 'ulid']);

it('retains alias originating space in shared storage and refuses silent owner substitution', function (): void {
    $alias = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('alias')->aliasOf('default')->channelType('messaging'))->get('alias');
    $source = DeliverySource::audit('alias-source');
    app(DeliveryWriter::class)->stage($alias->spaceId(), $source, 'test.delivery.send', 'endpoint', ledgerPayload());
    expect(ledgerTable()->value('originating_space'))->toBe('alias')
        ->and(fn () => app(DeliveryWriter::class)->stage(SpaceId::from('default'), $source, 'test.delivery.send', 'endpoint', ledgerPayload()))->toThrow(DeliveryIntentConflict::class);
});

it('keeps operational policy changes compatible but rejects a second payload version for an existing identity', function (): void {
    $space = SpaceId::from('default');
    $source = DeliverySource::audit('versioned');
    $id = app(DeliveryWriter::class)->stage($space, $source, 'test.delivery.send', 'endpoint', ledgerPayload());
    LedgerPlugin::$maxAttempts = 24;
    ChatomConfig::override([]);
    expect(app(DeliveryWriter::class)->stage($space, $source, 'test.delivery.send', 'endpoint', ledgerPayload()))->toEqual($id);
    LedgerPlugin::$version = 2;
    ChatomConfig::override([]);
    expect(fn () => app(DeliveryWriter::class)->stage($space, $source, 'test.delivery.send', 'endpoint', [...ledgerPayload(), 'version' => 2]))->toThrow(DeliveryIntentConflict::class)
        ->and(ledgerTable()->count())->toBe(1)
        ->and(ledgerTable()->value('handler_version'))->toBe(1);
});

it('compares source and destination identities as exact bytes on every database', function (): void {
    foreach ([['Case', 'endpoint'], ['case', 'endpoint'], ['Case', 'Endpoint'], ['Case', 'endpoint ']] as [$source, $destination]) {
        app(DeliveryWriter::class)->stage(SpaceId::from('default'), DeliverySource::audit($source), 'test.delivery.send', $destination, ledgerPayload());
    }
    expect(ledgerTable()->count())->toBe(4);
});

it('rejects objects nonfinite values recursive data and credentials before inserting', function (): void {
    $recursive = [];
    $recursive['self'] = &$recursive;
    foreach ([['object' => new stdClass], ['value' => INF], ['secret' => 'never persist'], ['nested' => ['api_key' => 'never persist']], $recursive] as $data) {
        expect(fn () => app(DeliveryWriter::class)->stage(SpaceId::from('default'), DeliverySource::audit('invalid'), 'test.delivery.send', 'endpoint', ledgerPayload($data)))
            ->toThrow(InvalidArgumentException::class);
    }
    expect(ledgerTable()->count())->toBe(0);
});

it('pins semantic tenant destination and audience identity independently of unrelated configuration', function (): void {
    $space = SpaceId::from('default');
    $source = DeliverySource::audit('semantic');
    $id = app(DeliveryWriter::class)->stage($space, $source, 'test.delivery.send', 'endpoint', ledgerPayload());
    $scope = json_decode(ledgerTable()->value('scope'), true, flags: JSON_THROW_ON_ERROR);
    ChatomConfig::set('chatom.pagination.default_limit', 21);
    $again = app(DeliveryWriter::class)->stage($space, $source, 'test.delivery.send', 'endpoint', ledgerPayload());
    expect($again)->toEqual($id)
        ->and(json_decode(ledgerTable()->value('scope'), true, flags: JSON_THROW_ON_ERROR))->toBe($scope);
    app()->instance(TenantContext::class, new class implements TenantContext
    {
        public function current(): ?TenantKey
        {
            return TenantKey::from('tenant-a');
        }
    });
    expect(fn () => app(DeliveryWriter::class)->stage($space, $source, 'test.delivery.send', 'endpoint', ledgerPayload()))->toThrow(DeliveryIntentConflict::class)
        ->and(fn () => app(DeliveryWriter::class)->stage($space, $source, 'test.delivery.send', 'endpoint', [...ledgerPayload(), 'audience_policy' => 'different']))->toThrow(DeliveryIntentConflict::class);
});

it('writes fanout progress only with a live current lease CAS and rolls it back independently of immutable content', function (): void {
    $space = SpaceId::from('default');
    $id = app(DeliveryWriter::class)->stage($space, DeliverySource::event('checkpoint'), 'test.delivery.send', 'endpoint', ledgerPayload());
    $token = (string) Str::uuid7();
    // Seed the core-owned fanout lease directly; its page handler is not under test.
    ledgerTable()->update(['consumer_key' => 'core.push.fanout', 'status' => 'leased', 'lease_token' => $token, 'leased_until' => '2099-01-01 00:00:00']);
    $immutable = (array) ledgerTable()->first(['payload', 'scope', 'content_hash']);
    $progress = app(DeliveryProgress::class);
    expect($progress->store($space, $id, (string) Str::uuid7(), ['last_member_id' => '00000000-0000-7000-8000-000000000100']))->toBeFalse()
        ->and(ledgerTable()->value('progress'))->toBeNull();
    expect(fn () => app(SpaceTransactions::class)->run($space, function () use ($space, $id, $token, $progress): void {
        expect($progress->store($space, $id, $token, ['last_member_id' => '00000000-0000-7000-8000-000000000100']))->toBeTrue();

        throw new RuntimeException('page rollback');
    }))->toThrow(RuntimeException::class, 'page rollback');
    expect(ledgerTable()->value('progress'))->toBeNull();
    expect($progress->store($space, $id, $token, ['last_member_id' => '00000000-0000-7000-8000-000000000100']))->toBeTrue()
        ->and((array) ledgerTable()->first(['payload', 'scope', 'content_hash']))->toBe($immutable);
    ledgerTable()->update(['cancel_requested_at' => '2000-01-01 00:00:00']);
    expect($progress->store($space, $id, $token, ['last_member_id' => '00000000-0000-7000-8000-000000000200']))->toBeFalse();
    ledgerTable()->update(['cancel_requested_at' => null, 'leased_until' => '2000-01-01 00:00:00']);
    expect($progress->store($space, $id, $token, ['last_member_id' => '00000000-0000-7000-8000-000000000200']))->toBeFalse();
    ledgerTable()->update(['leased_until' => '2099-01-01 00:00:00', 'consumer_key' => 'test.delivery.send']);
    expect($progress->store($space, $id, $token, ['last_member_id' => '00000000-0000-7000-8000-000000000200']))->toBeFalse();
});
