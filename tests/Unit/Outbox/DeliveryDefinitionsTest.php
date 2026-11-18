<?php

declare(strict_types=1);

namespace Chatom\Tests\Unit\Outbox\DeliveryDefinitions;

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Enums\DeliveryOutcome;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use stdClass;

final class RuntimeOnlyHandler implements DeliveryHandler
{
    public function __construct(string $runtimeSecret)
    {
        throw new LogicException('The compiler must never construct a runtime handler.');
    }

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        return DeliveryResult::succeeded();
    }
}

abstract class AbstractHandler implements DeliveryHandler {}

final class DefinitionsPlugin implements ChatomExtension, ExtensionPlugin
{
    /** @var list<DeliveryDefinition> */
    public static array $definitions = [];

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.delivery');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        foreach (self::$definitions as $definition) {
            $registrar->delivery($definition);
        }
    }
}

it('compiles owned typed declarations and caches them without constructing handlers', function (): void {
    DefinitionsPlugin::$definitions = [new DeliveryDefinition('acme.delivery.send', RuntimeOnlyHandler::class, 2, [1, 2])];
    $graph = (new PluginGraphCompiler)->compile([DefinitionsPlugin::class]);
    $codec = new DefinitionsCodec;
    $cached = $codec->decode($codec->encode($graph));

    expect($cached)->toEqual($graph)
        ->and($cached->deliveryOwners)->toBe(['acme.delivery.send' => 'acme.delivery', 'core.audit' => 'core', 'core.push' => 'core', 'core.push.fanout' => 'core'])
        ->and($cached->deliveries['acme.delivery.send']->supportedVersions)->toBe([1, 2])
        ->and(array_keys((new PluginGraphCompiler)->compile([DefinitionsPlugin::class], ['acme.delivery'])->deliveries))->toBe(['core.audit', 'core.push', 'core.push.fanout']);
});

it('rejects invalid payload-version declarations and unsafe timeout policies', function (int $version, array $support, int $lease, int $timeout): void {
    expect(fn () => new DeliveryDefinition('acme.delivery.send', RuntimeOnlyHandler::class, $version, $support, leaseSeconds: $lease, timeoutSeconds: $timeout))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty support' => [1, [], 120, 60],
    'version missing' => [2, [1], 120, 60],
    'duplicate support' => [1, [1, 1], 120, 60],
    'zero version' => [0, [0], 120, 60],
    'string support' => [1, [1, '2'], 120, 60],
    'no timeout' => [1, [1], 120, 0],
    'insufficient lease margin' => [1, [1], 60, 51],
]);

it('rejects duplicate keys reserved core keys foreign ownership and nonhandlers', function (string $key, string $handler, bool $duplicate): void {
    $definition = new DeliveryDefinition($key, $handler, 1, [1]);
    DefinitionsPlugin::$definitions = $duplicate ? [$definition, $definition] : [$definition];

    expect(fn () => (new PluginGraphCompiler)->compile([DefinitionsPlugin::class]))->toThrow(InvalidPluginGraphException::class);
})->with([
    'duplicate within owner' => ['acme.delivery.send', RuntimeOnlyHandler::class, true],
    'reserved core key' => ['core.push.fanout', RuntimeOnlyHandler::class, false],
    'reserved recipient push key' => ['core.push', RuntimeOnlyHandler::class, false],
    'foreign owner prefix' => ['another.plugin.send', RuntimeOnlyHandler::class, false],
    'wrong interface' => ['acme.delivery.send', stdClass::class, false],
    'abstract handler' => ['acme.delivery.send', AbstractHandler::class, false],
]);

it('exposes a closed result algebra including the internal advancing-checkpoint continuation', function (): void {
    $at = new DateTimeImmutable('2030-01-01T00:00:00Z');
    expect(DeliveryResult::succeeded()->outcome)->toBe(DeliveryOutcome::Succeeded)
        ->and(DeliveryResult::retry($at, 'TEMPORARY')->availableAt)->toBe($at)
        ->and(DeliveryResult::permanentFailure('INVALID')->outcome)->toBe(DeliveryOutcome::PermanentFailure)
        ->and(DeliveryResult::cancelled('VISIBILITY_REVOKED')->reason)->toBe('VISIBILITY_REVOKED')
        ->and(DeliveryResult::continued($at)->outcome)->toBe(DeliveryOutcome::Continued)
        ->and(DeliveryResult::continued($at)->availableAt)->toBe($at)
        ->and(fn () => DeliveryResult::retry($at, 'secret body with spaces'))->toThrow(InvalidArgumentException::class);
});

it('copies serializable record data and derives a stable idempotency key', function (): void {
    $mutable = 'original';
    $payload = ['value' => &$mutable];
    $id = DeliveryId::from('019a2801-1234-7000-8000-000000000001');
    $record = new DeliveryRecord($id, DeliverySource::audit('audit-1'), null, SpaceId::from('default'), 'acme.delivery.send', 'destination', 1, 2, $payload, []);
    $mutable = 'changed';
    expect($record->payload)->toBe(['value' => 'original'])
        ->and($record->idempotencyKey)->toBe('chatom.delivery:'.$id->value)
        ->and($record->progress)->toBeNull()
        ->and(fn () => new DeliveryRecord($id, DeliverySource::event('event-1'), 'event-1', SpaceId::from('default'), 'acme.delivery.send', 'destination', 1, 1, ['object' => new stdClass], []))
        ->toThrow(InvalidArgumentException::class);
});
