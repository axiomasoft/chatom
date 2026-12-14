<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Outbox;

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Space;
use Closure;
use Illuminate\Database\Query\Builder;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use RuntimeException;

final class RelayFixture
{
    public static int $version = 1;

    public static array $supported = [1];

    public static int $maxAttempts = 3;

    public static bool $enabled = true;

    public static bool $failFanout = false;

    public static ?Closure $handler = null;

    public static array $sent = [];

    public static ?string $tenant = null;

    public static function boot(): void
    {
        self::$version = 1;
        self::$supported = [1];
        self::$maxAttempts = 3;
        self::$enabled = true;
        self::$failFanout = false;
        self::$handler = null;
        self::$sent = [];
        self::$tenant = null;
        ChatomConfig::resetFixtures(app());
        Plugins::add(app(), RelayFixturePlugin::class);
        self::bindTenant();
    }

    public static function bindTenant(): void
    {
        app()->instance(TenantContext::class, new class implements TenantContext
        {
            public function current(): ?TenantKey
            {
                return RelayFixture::$tenant === null ? null : TenantKey::from(RelayFixture::$tenant);
            }
        });
    }

    public static function reload(): void
    {
        ChatomConfig::override([]);
        self::bindTenant();
    }

    public static function space(): SpaceId
    {
        return SpaceId::from('default');
    }

    public static function stage(string $source = 'source', string $destination = 'endpoint', ?SpaceId $space = null, array $extra = []): DeliveryId
    {
        $space ??= self::space();

        return app(SpaceTransactions::class)->run($space, fn () => app(DeliveryWriter::class)->stage($space,
            DeliverySource::event($source), 'test.relay.send', $destination,
            [...self::payload(), ...$extra]));
    }

    public static function payload(): array
    {
        return ['version' => self::$version, 'destination_revision' => 'endpoint-v1', 'audience_policy' => 'private-v1'];
    }

    public static function cursor(int $ordinal): string
    {
        return match (app(SpaceDefinitions::class)->default()->idStrategyKey()) {
            'bigint' => (string) $ordinal,
            'ulid' => sprintf('%026d', $ordinal),
            default => '00000000-0000-7000-8000-'.sprintf('%012d', $ordinal),
        };
    }

    public static function row(?SpaceId $space = null): Builder
    {
        return app(DeliveryLeases::class)->rows($space ?? self::space());
    }

    public static function expire(?SpaceId $space = null): void
    {
        $space ??= self::space();
        $connection = app(SpaceTransactions::class)->connection($space);
        self::row($space)->where('status', 'leased')->update(['leased_until' => DeliveryClock::offset($connection, -1)]);
    }

    public static function due(?SpaceId $space = null): void
    {
        $space ??= self::space();
        self::row($space)->update(['available_at' => DeliveryClock::now(app(SpaceTransactions::class)->connection($space))]);
    }
}

final class RelayFixtureHandler implements DeliveryHandler
{
    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        expect(app(SpaceTransactions::class)->connection($delivery->space)->transactionLevel())->toBe(0);

        if (RelayFixture::$handler !== null) {
            return (RelayFixture::$handler)($delivery);
        }
        RelayFixture::$sent[] = $delivery;

        return DeliveryResult::succeeded();
    }
}

final class RelayFixtureConsumer implements OutboxConsumer
{
    public function key(): string
    {
        return 'test.relay';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if ($record->event !== 'test.relay.accepted') {
            return false;
        }
        for ($i = 1; $i <= 3; $i++) {
            if ($i === 3 && RelayFixture::$failFanout) {
                throw new RuntimeException('third consumer staging fault');
            }
            app(DeliveryWriter::class)->stage($space->spaceId(), DeliverySource::event($record->eventId), 'test.relay.send', 'endpoint-'.$i, RelayFixture::payload());
        }

        return true;
    }
}

final class RelayFixturePlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.relay');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        if (RelayFixture::$enabled) {
            $registrar->delivery(new DeliveryDefinition('test.relay.send', RelayFixtureHandler::class, RelayFixture::$version,
                RelayFixture::$supported, maxAttempts: RelayFixture::$maxAttempts));
        }
        $registrar->outboxConsumerDefinition(new OutboxConsumerDefinition('test.relay', RelayFixtureConsumer::class));
    }
}
