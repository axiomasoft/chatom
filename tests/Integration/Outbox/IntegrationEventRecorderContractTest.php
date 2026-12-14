<?php

declare(strict_types=1);

namespace Acme\Recording;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Events\Contracts\IntegrationEventHandler;
use Chatom\Events\Contracts\IntegrationEvents;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventDelivery;
use Chatom\Events\EventFamily;
use Chatom\Events\EventId;
use Chatom\Events\EventSubscription;
use Chatom\Events\IntegrationEvent;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Space;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use InvalidArgumentException;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use RuntimeException;

uses(DatabaseMigrations::class);

final class RecordingTenants implements TenantContext
{
    public static ?TenantKey $tenant = null;

    public function current(): ?TenantKey
    {
        return self::$tenant;
    }
}

final readonly class Produce
{
    public function __construct(public string $mode = 'valid') {}
}

final class Producer implements Stage
{
    public function handle(OperationContext $context): void
    {
        $context->put(app(Channels::class)->create(new CreateChannel('messaging', $context->actor(), $context->space())));
    }
}

final class Authorize implements Stage
{
    public function handle(OperationContext $context): void
    {
        if ($context->actor()->type !== 'user' || $context->actor()->id !== '11111111-1111-4111-8111-111111111111') {
            throw new LogicException('Fixture producer refuses another actor.');
        }
    }
}

final class Record implements Stage
{
    public static ?OperationContext $captured = null;

    public static ?EventId $id = null;

    public function handle(OperationContext $context): void
    {
        self::$captured = $context;
        $channel = $context->get(ChannelView::class);
        $mode = $context->command()->mode;

        if ($mode === 'tenant') {
            RecordingTenants::$tenant = TenantKey::from('different');
        }
        $event = new IntegrationEvent(
            match ($mode) {
                'owner' => 'chatom.forum.read.advanced',
                'unknown' => 'acme.recording.unknown',
                'version' => 'acme.recording.created.v2',
                default => 'acme.recording.created',
            },
            'created', $mode === 'subject' ? 'foreign/channel' : 'recording/channels/'.$channel->id->value,
            ['channel_id' => $mode === 'schema' ? 123 : $channel->id->value, ...($mode === 'privacy' ? ['note' => 'secret'] : [])],
        );
        self::$id = app(IntegrationEvents::class)->record($context, $event);

        if ($mode === 'duplicate') {
            app(IntegrationEvents::class)->record($context, $event);
        }

        if ($mode === 'rollback') {
            throw new RuntimeException('fault after event and delivery staging');
        }
    }
}

final class Handler implements IntegrationEventHandler
{
    public static array $received = [];

    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;

        if (app(SpaceTransactions::class)->connection(SpaceId::from('default'))->transactionLevel() !== 0) {
            throw new LogicException('Handlers must not be constructed during Record.');
        }
    }

    public function deliver(EventDelivery $event): DeliveryResult
    {
        self::$received[$event->idempotencyKey] = $event;

        return DeliveryResult::succeeded();
    }
}

final class UnsubscribedConsumer implements OutboxConsumer
{
    public static bool $received = false;

    public function key(): string
    {
        return 'unsubscribed-generic';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if ($record->event === 'acme.recording.created') {
            self::$received = true;
        }

        return false;
    }
}

final class RecordingPlugin implements ChatomExtension, ExtensionPlugin
{
    public static string $root;

    public static Phase $phase = Phase::Record;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.recording', resourceRoot: self::$root);
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $key = 'acme.recording.created';
        $registrar->eventFamily(new EventFamily($key, $key, EventKind::DomainFact, EventAudience::Process, $key, 'none', 'view',
            owner: 'acme.recording', wireType: $key, recipientPolicy: EventRecipientPolicy::Actor))
            ->eventSubscription(new EventSubscription('acme.recording.capture', [$key], Handler::class, EventRecipientPolicy::Actor))
            ->outboxConsumerDefinition(new OutboxConsumerDefinition('unsubscribed-generic', UnsubscribedConsumer::class))
            ->operation(OperationDefinition::make('recording.produce')->command(Produce::class))
            ->stage(StageDefinition::make('recording.authorize')->for('recording.produce')->in(Phase::Authorize)->handledBy(Authorize::class))
            ->stage(StageDefinition::make('recording.reauthorize')->for('recording.produce')->in(Phase::Reauthorize)->handledBy(Authorize::class))
            ->stage(StageDefinition::make('recording.persist')->for('recording.produce')->in(Phase::Persist)->effects(Effects::Db)->handledBy(Producer::class))
            ->stage(StageDefinition::make('recording.record')->for('recording.produce')->in(self::$phase)->effects(Effects::Db)->handledBy(Record::class));
    }
}

function recorderRows(string $table): Builder
{
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('default'));

    return app(SpaceTransactions::class)->connection($space->spaceId())->table($space->table($table));
}

function produce(string $mode = 'valid'): void
{
    app(Operations::class)->run('recording.produce', SpaceId::from('default'),
        ActorRef::of('user', '11111111-1111-4111-8111-111111111111'), new Produce($mode));
}

beforeEach(function (): void {
    RecordingPlugin::$phase = Phase::Record;
    Handler::$received = [];
    Handler::$constructed = 0;
    RecordingTenants::$tenant = null;
    UnsubscribedConsumer::$received = false;
    Record::$captured = null;
    Record::$id = null;
    RecordingPlugin::$root = sys_get_temp_dir().'/chatom-recording-'.bin2hex(random_bytes(6));
    mkdir(RecordingPlugin::$root.'/contracts/events', 0777, true);
    file_put_contents(RecordingPlugin::$root.'/contracts/events/acme.recording.created.json',
        json_encode(['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$id' => 'urn:chatom:event:acme.recording.created:1',
            'type' => 'object', 'additionalProperties' => false, 'required' => ['channel_id'],
            'properties' => ['channel_id' => ['type' => 'string']]], JSON_THROW_ON_ERROR));
    ChatomConfig::resetFixtures(app());
    Plugins::add(app(), RecordingPlugin::class);
    // The booted registry may already have been resolved by an earlier fixture.
    // Recompile its dependants as well as RuntimeDefinitions after registration.
    ChatomConfig::override([]);
    app()->instance(TenantContext::class, new RecordingTenants);
});

afterEach(function (): void {
    unlink(RecordingPlugin::$root.'/contracts/events/acme.recording.created.json');
    rmdir(RecordingPlugin::$root.'/contracts/events');
    rmdir(RecordingPlugin::$root.'/contracts');
    rmdir(RecordingPlugin::$root);
    Record::$captured = null;
});

it('records an independent unknown typed family and delivers the same UUID through the existing durable ledger', function (): void {
    produce();
    $row = recorderRows('outbox')->where('event', 'acme.recording.created')->first();
    $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
    expect($row->event_id)->toBe(Record::$id->value)
        ->and($payload['envelope']['id'])->toBe($row->event_id)
        ->and($payload['envelope']['type'])->toBe('acme.recording.created')
        ->and($payload['envelope']['dataschema'])->toBe('urn:chatom:event:acme.recording.created:1')
        ->and($payload['envelope'])->not->toHaveKey('chatomrevision')
        ->and(Handler::$received)->toBe([])
        ->and(Handler::$constructed)->toBe(0)
        ->and(UnsubscribedConsumer::$received)->toBeFalse()
        ->and(recorderRows('outbox_deliveries')->where('source_event_id', $row->event_id)->count())->toBe(1);
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 10);
    expect(recorderRows('outbox_deliveries')->where('source_event_id', $row->event_id)->value('status'))->toBe('succeeded')
        ->and(Handler::$constructed)->toBe(1)
        ->and(Handler::$received)->toHaveCount(1);
    $received = array_values(Handler::$received)[0];
    expect($received->eventId->value)->toBe($row->event_id)
        ->and((string) $received->recipient)->toBe('user:11111111-1111-4111-8111-111111111111')
        ->and($received->envelope)->toEqual($payload['envelope'])
        ->and(recorderRows('outbox_deliveries')->where('source_event_id', $row->event_id)->value('status'))->toBe('succeeded');
});

it('rejects duplicate occurrences unknown families wrong schemas and rolls domain and intent back together', function (string $mode): void {
    $before = [recorderRows('channels')->count(), recorderRows('outbox')->count(), recorderRows('outbox_deliveries')->count()];
    $exception = match ($mode) {
        'duplicate' => LogicException::class,
        'rollback' => RuntimeException::class,
        default => InvalidArgumentException::class,
    };
    $diagnostic = match ($mode) {
        'duplicate' => 'INTEGRATION_EVENT_OCCURRENCE_CONFLICT',
        'unknown', 'version', 'owner' => 'INTEGRATION_EVENT_OWNER_OR_FAMILY_INVALID',
        'schema', 'privacy' => 'INTEGRATION_EVENT_PAYLOAD_INVALID',
        'subject' => 'INTEGRATION_EVENT_SUBJECT_NAMESPACE_INVALID',
        'tenant' => 'INTEGRATION_EVENT_SPACE_OR_VISIBILITY_INVALID',
        'rollback' => 'fault after event and delivery staging',
    };
    expect(fn () => produce($mode))->toThrow($exception, $diagnostic)
        ->and([recorderRows('channels')->count(), recorderRows('outbox')->count(), recorderRows('outbox_deliveries')->count()])->toBe($before)
        ->and(Handler::$received)->toBe([]);
})->with(['duplicate', 'unknown', 'version', 'schema', 'privacy', 'subject', 'owner', 'tenant', 'rollback']);

it('refuses a live Project phase and a stale Record context even inside a new transaction', function (): void {
    RecordingPlugin::$phase = Phase::Project;
    ChatomConfig::resetFixtures(app());
    expect(fn () => produce())->toThrow(LogicException::class);
    RecordingPlugin::$phase = Phase::Record;
    ChatomConfig::resetFixtures(app());
    produce();
    $event = new IntegrationEvent('acme.recording.created', 'late', 'recording/late', ['channel_id' => 'late']);
    expect(fn () => app(SpaceTransactions::class)->run(SpaceId::from('default'),
        fn () => app(IntegrationEvents::class)->record(Record::$captured, $event)))->toThrow(LogicException::class);
});
