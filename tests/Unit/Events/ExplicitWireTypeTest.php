<?php

declare(strict_types=1);

namespace Chatom\Tests\Events;

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Events\Contracts\IntegrationEventHandler;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventDelivery;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\EventSubscription;
use Chatom\Events\IntegrationEvent;
use Chatom\Events\Internal\EventSchema;
use Chatom\Events\Internal\IntegrationSubscriptionDelivery;
use Chatom\Forum\Internal\Events\ForumEventCatalogue;
use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\Internal\Events\ForumFact;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Webhooks\Internal\Services\PayloadAudience;
use Error;
use InvalidArgumentException;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use ReflectionClass;
use stdClass;

final class WirePlugin implements ChatomExtension, ExtensionPlugin
{
    public static string $owner = 'acme.events';

    public static array $families = [];

    public static array $subscriptions = [];

    public static string $resources;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(self::$owner, resourceRoot: self::$resources);
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        foreach (self::$families as $family) {
            $registrar->eventFamily($family);
        }
        foreach (self::$subscriptions as $subscription) {
            $registrar->eventSubscription($subscription);
        }
    }
}

function wireFamily(string $key, int $version = 1, ?string $type = null, string $owner = 'acme.events'): EventFamily
{
    return new EventFamily($key, $key, EventKind::DomainFact, EventAudience::Process, $key, 'none', 'view',
        schemaVersion: $version, owner: $owner, wireType: $type ?? $key, recipientPolicy: EventRecipientPolicy::Actor);
}

beforeEach(function (): void {
    WirePlugin::$owner = 'acme.events';
    WirePlugin::$resources = sys_get_temp_dir().'/chatom-wire-'.bin2hex(random_bytes(6));
    mkdir(WirePlugin::$resources.'/contracts/events', 0777, true);
    WirePlugin::$families = [];
    WirePlugin::$subscriptions = [];
});

afterEach(function (): void {
    foreach (glob(WirePlugin::$resources.'/contracts/events/*.json') ?: [] as $file) {
        unlink($file);
    }
    rmdir(WirePlugin::$resources.'/contracts/events');
    rmdir(WirePlugin::$resources.'/contracts');
    rmdir(WirePlugin::$resources);
});

function wireSchemas(): void
{
    foreach (WirePlugin::$families as $family) {
        file_put_contents(WirePlugin::$resources.'/contracts/events/'.$family->schema.'.json',
            json_encode(['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$id' => $family->dataschema(),
                'type' => 'object', 'additionalProperties' => false, 'required' => ['id'],
                'properties' => ['id' => ['type' => 'string']]], JSON_THROW_ON_ERROR));
    }
}

it('preserves all legacy names and separates explicit unsuffixed v1 from v2 with cache parity', function (): void {
    $legacy = EventFamilyRegistry::withDefaults()->requireWire('message.created');
    expect($legacy->type())->toBe('chatom.message.created')->and($legacy->family)->toBe('message.sent');
    WirePlugin::$families = [wireFamily('acme.events.changed'), wireFamily('acme.events.changed.v2', 2)];
    wireSchemas();
    $graph = (new PluginGraphCompiler)->compile([WirePlugin::class]);
    $codec = new DefinitionsCodec;
    $copy = $codec->decode($codec->encode($graph));
    expect($copy->eventFamilies[0]->type())->toBe('acme.events.changed')
        ->and($copy->eventFamilies[0]->dataschema())->toBe('urn:chatom:event:acme.events.changed:1')
        ->and($copy->eventFamilies[1]->type())->toBe('acme.events.changed.v2')
        ->and($copy->eventFamilies[1]->dataschema())->toBe('urn:chatom:event:acme.events.changed.v2:2')
        ->and($copy->eventSchemas)->toBe($graph->eventSchemas);
    ConformanceProofControl::verify('tests/Unit/Events/ExplicitWireTypeTest.php::preserves all legacy names and separates explicit unsuffixed v1 from v2 with cache parity', 'event-wire/v1', [
        'legacy' => [$legacy->type(), $legacy->family],
        'types' => array_map(static fn ($family): array => [$family->type(), $family->dataschema()], $copy->eventFamilies),
        'schemas_match' => $copy->eventSchemas === $graph->eventSchemas,
        'outcome' => $copy->eventSchemas === $graph->eventSchemas ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('rejects double prefix incorrect version foreign namespace and legacy rendered collisions', function (string $case): void {
    $family = match ($case) {
        'prefix' => wireFamily('acme.events.changed', type: 'chatom.acme.events.changed'),
        'v1' => wireFamily('acme.events.changed.v1'),
        'v2' => wireFamily('acme.events.changed', 2),
        'foreign' => wireFamily('other.events.changed'),
        'collision' => wireFamily('chatom.message.created', owner: 'chatom.message'),
    };
    WirePlugin::$owner = $family->owner;
    WirePlugin::$families = [$family];
    wireSchemas();
    expect(fn () => (new PluginGraphCompiler)->compile([WirePlugin::class]))->toThrow(InvalidPluginGraphException::class,
        $case === 'collision' ? 'event rendered type chatom.message.created' : 'PLUGIN_INVALID_CONTRIBUTION');
})->with(['prefix', 'v1', 'v2', 'foreign', 'collision']);

it('catalogues ten versioned Forum facts with separate revision audience and recipient semantics', function (): void {
    $families = ForumEventCatalogue::families();
    $fact = ForumEventFacts::topic('vote.changed', 'topic', ['score' => 1])->events[0];
    expect($fact)->toBeInstanceOf(ForumFact::class)
        ->and($fact)->not->toBeInstanceOf(IntegrationEvent::class)
        ->and(fn () => new ForumFact('vote.changed', 'topic', ['model' => new stdClass]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ForumFact('vote.changed', 'topic', ['invalid numeric key']))->toThrow(InvalidArgumentException::class);
    expect($families)->toHaveCount(10)
        ->and(array_column(EventAudience::cases(), 'value'))->toBe(['shared', 'viewer', 'presence', 'process'])
        ->and((new ReflectionClass(EventEnvelope::class))->isFinal())->toBeTrue()
        ->and((new ReflectionClass(EventEnvelope::class))->isReadOnly())->toBeTrue()
        ->and((new ReflectionClass(IntegrationEvent::class))->isReadOnly())->toBeTrue();
    foreach ($families as $i => $family) {
        expect($family->family)->toBe($family->wireKey)->toBe($family->type())
            ->and($family->kind)->toBe(EventKind::DomainFact)
            ->and($family->audience)->toBe($i < 5 ? EventAudience::Shared : EventAudience::Process)
            ->and($family->dataschema())->toBe('urn:chatom:event:'.$family->type().':1');
        EventSchema::compile(file_get_contents(dirname(__DIR__, 3).'/packages/forum/resources/contracts/events/'.$family->schema.'.json'), $family);
    }
    expect($families[1]->revisionScope)->toBe('none')
        ->and($families[2]->revisionScope)->toBe('none')
        ->and($families[3]->revisionScope)->toBe('message')
        ->and($families[3]->metadataTombstone)->toBeTrue()
        ->and($families[4]->metadataTombstone)->toBeFalse();
    ConformanceProofControl::verify('tests/Unit/Events/ExplicitWireTypeTest.php::catalogues ten versioned Forum facts with separate revision audience and recipient semantics', 'event-wire/v1', [
        'families' => array_map(static fn ($family): array => ['family' => $family->family, 'type' => $family->type(),
            'schema' => $family->dataschema(), 'kind' => $family->kind->value, 'audience' => $family->audience->value,
            'recipients' => $family->recipientPolicy->value, 'revision' => $family->revisionScope, 'tombstone' => $family->metadataTombstone], $families),
        'fact_class' => $fact::class,
        'envelope' => ['final' => (new ReflectionClass(EventEnvelope::class))->isFinal(), 'readonly' => (new ReflectionClass(EventEnvelope::class))->isReadOnly()],
        'outcome' => count($families) === 10 ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('copies immutable JSON without retaining references and rejects objects and fake revision zero', function (): void {
    $id = 'one';
    $nested = ['id' => &$id];
    $event = new IntegrationEvent('acme.events.changed', 'changed', 'events/one', ['nested' => $nested]);
    $id = 'two';
    expect($event->data)->toBe(['nested' => ['id' => 'one']])
        ->and(fn () => $event->data['nested']['id'] = 'three')->toThrow(Error::class)
        ->and(fn () => new IntegrationEvent('a', 'b', 'c', ['model' => new stdClass]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new IntegrationEvent('a', 'b', 'c', [], 0))->toThrow(InvalidArgumentException::class);
});

it('retains the legacy host sink Implement ABI and the closed core enum without Forum cases', function (): void {
    $sink = new class implements OutboundEventSink
    {
        public array $seen = [];

        public function dispatch(OutboxEvent $event, array $payload, ?string $space = null): void
        {
            $this->seen[] = [$event->value, $payload, $space];
        }
    };
    $sink->dispatch(OutboxEvent::MessageCreated, ['id' => 'one'], 'default');
    expect($sink->seen)->toBe([['message.created', ['id' => 'one'], 'default']])
        ->and(array_map(static fn ($method) => $method->name, (new ReflectionClass(OutboundEventSink::class))->getMethods()))->toBe(['dispatch'])
        ->and(array_filter(OutboxEvent::cases(), static fn ($case): bool => str_contains($case->value, 'forum')))->toBe([]);
});

it('keeps the readonly envelope deeply immutable without retaining object or reference inputs', function (): void {
    $wrap = static fn (array $data): EventEnvelope => new EventEnvelope('1.0', 'one', 'chatom://app/spaces/default',
        'acme.events.changed', '2026-10-27T00:00:00Z', 'application/json', 'urn:chatom:event:acme.events.changed:1',
        'events/one', 'default', null, 'system', null, null, $data);
    $value = 'one';
    $data = ['nested' => ['id' => &$value]];
    $envelope = $wrap($data);
    $value = 'two';
    expect($envelope->toArray()['data'])->toBe(['nested' => ['id' => 'one']])
        ->and(fn () => $wrap(['model' => new stdClass]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $envelope->data['nested']['id'] = 'two')->toThrow(Error::class);
    ConformanceProofControl::verify('tests/Unit/Events/ExplicitWireTypeTest.php::keeps the readonly envelope deeply immutable without retaining object or reference inputs', 'event-wire/v1', [
        'data' => $envelope->toArray()['data'],
        'invalid_inputs' => ConformanceProofControl::exceptions([
            'object' => fn () => $wrap(['model' => new stdClass]),
            'mutation' => fn () => $envelope->data['nested']['id'] = 'two',
        ]),
        'outcome' => $envelope->toArray()['data'] === ['nested' => ['id' => 'one']] ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

abstract class AbstractWireHandler implements IntegrationEventHandler {}

it('keeps broadcast delivery metadata and viewer projections out of the shared webhook wire', function (): void {
    $family = EventFamilyRegistry::withDefaults()->requireWire('extension.updated');
    $projected = (new PayloadAudience)->project($family, [
        'message_id' => 'one', 'data' => ['count' => 3],
        'viewer_state' => ['voted' => true],
        '__broadcast' => [['recipient' => ['type' => 'user', 'id' => 'private'],
            'envelope' => ['data' => ['viewer_state' => ['voted' => true]]]]],
    ], null);
    expect($projected)->toBe(['message_id' => 'one', 'data' => ['count' => 3]])
        ->and(json_encode($projected))->not->toContain('private')->not->toContain('voted');
    ConformanceProofControl::verify('tests/Unit/Events/ExplicitWireTypeTest.php::keeps broadcast delivery metadata and viewer projections out of the shared webhook wire', 'event-wire/v1', [
        'shared_payload' => $projected, 'outcome' => $projected === ['message_id' => 'one', 'data' => ['count' => 3]] ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

final class ConcreteWireHandler implements IntegrationEventHandler
{
    public function __construct(string $runtimeCredential)
    {
        throw new LogicException('Compile must never construct a runtime handler.');
    }

    public function deliver(EventDelivery $event): DeliveryResult
    {
        return DeliveryResult::succeeded();
    }
}

it('compiles exact subscriptions without constructing handlers and rejects absent schemas abstract handlers and policy mismatches', function (): void {
    WirePlugin::$families = [wireFamily('acme.events.changed')];
    expect(fn () => (new PluginGraphCompiler)->compile([WirePlugin::class]))
        ->toThrow(InvalidPluginGraphException::class, 'schema is missing');
    wireSchemas();
    foreach ([
        ['acme.events.changed', AbstractWireHandler::class, EventRecipientPolicy::Actor],
        ['acme.events.changed.v1', ConcreteWireHandler::class, EventRecipientPolicy::Actor],
        ['acme.events.changed', ConcreteWireHandler::class, EventRecipientPolicy::Channel],
    ] as [$key, $handler, $policy]) {
        WirePlugin::$subscriptions = [new EventSubscription('acme.events.consume', [$key], $handler, $policy)];
        expect(fn () => (new PluginGraphCompiler)->compile([WirePlugin::class]))->toThrow(InvalidPluginGraphException::class);
    }
    WirePlugin::$subscriptions = [new EventSubscription('acme.events.consume', ['acme.events.changed'], ConcreteWireHandler::class, EventRecipientPolicy::Actor)];
    $graph = (new PluginGraphCompiler)->compile([WirePlugin::class]);
    $codec = new DefinitionsCodec;
    $copy = $codec->decode($codec->encode($graph));
    expect($copy->eventSubscriptions['acme.events.consume']->handler)->toBe(ConcreteWireHandler::class)
        ->and($copy->deliveries['acme.events.consume']->handler)->toBe(IntegrationSubscriptionDelivery::class);
});
