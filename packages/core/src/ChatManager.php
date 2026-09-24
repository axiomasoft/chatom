<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Contracts\Drivers\BroadcastDriver;
use Chatom\Contracts\Drivers\PushDriver;
use Chatom\Contracts\Drivers\SearchDriver;
use Chatom\Contracts\Drivers\StorageDriver;
use Chatom\Contracts\Presence\PresenceStore;
use Chatom\Drivers\Broadcast\LaravelEchoBroadcastDriver;
use Chatom\Drivers\Broadcast\NullBroadcastDriver;
use Chatom\Drivers\Broadcast\RedisBroadcastDriver;
use Chatom\Drivers\Push\NullPushDriver;
use Chatom\Drivers\Search\DatabaseSearchDriver;
use Chatom\Drivers\Search\NullSearchDriver;
use Chatom\Drivers\Storage\FlysystemStorageDriver;
use Chatom\Drivers\Storage\NullStorageDriver;
use Chatom\Panels\PanelRegistry;
use Chatom\Presence\ArrayPresenceStore;
use Chatom\Presence\CachePresenceStore;
use Chatom\Presence\RedisPresenceStore;
use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use InvalidArgumentException;

/**
 * Driver registry for chatom's swappable infrastructure (ADR-004), following
 * the Laravel Manager pattern used by Cache/Queue: a config-keyed name resolves
 * to a registered factory, and resolved instances are cached per type+name.
 *
 * Built-ins cover both the zero-dependency defaults (Null transports, the
 * Array/Cache presence stores) and the real drivers (Echo/Redis broadcast,
 * Flysystem storage, Database search, Redis presence). A consumer registers
 * further custom transports via {@see extend()}. Resolving an unknown or
 * not-yet-registered name fails fast with a clear exception (F4) rather than
 * silently falling back — config flags mean what they say.
 */
final class ChatManager
{
    private const TYPE_CONTRACTS = [
        'broadcast' => BroadcastDriver::class,
        'storage' => StorageDriver::class,
        'push' => PushDriver::class,
        'search' => SearchDriver::class,
        'presence' => PresenceStore::class,
    ];

    /**
     * Registered factories, indexed by type then driver name.
     *
     * @var array<string, array<string, Closure>>
     */
    private array $factories = [];

    /**
     * Resolved singletons, indexed by type then driver name.
     *
     * @var array<string, array<string, object>>
     */
    private array $resolved = [];

    public function __construct(
        private readonly Container $container,
    ) {
        $this->registerBuiltins();
    }

    public function broadcastDriver(?string $name = null): BroadcastDriver
    {
        /** @var BroadcastDriver $driver */
        $driver = $this->resolve(type: 'broadcast', name: $name);

        return $driver;
    }

    public function storageDriver(?string $name = null): StorageDriver
    {
        /** @var StorageDriver $driver */
        $driver = $this->resolve(type: 'storage', name: $name);

        return $driver;
    }

    public function pushDriver(?string $name = null): PushDriver
    {
        /** @var PushDriver $driver */
        $driver = $this->resolve(type: 'push', name: $name);

        return $driver;
    }

    public function searchDriver(?string $name = null): SearchDriver
    {
        /** @var SearchDriver $driver */
        $driver = $this->resolve(type: 'search', name: $name);

        return $driver;
    }

    public function presenceStore(?string $name = null): PresenceStore
    {
        /** @var PresenceStore $store */
        $store = $this->resolve(type: 'presence', name: $name);

        return $store;
    }

    /**
     * Registers a custom driver factory under a type (broadcast|storage|push|
     * search|presence). Overrides any built-in of the same name and clears its
     * cached instance so the next resolution rebuilds it.
     */
    public function extend(string $type, string $name, Closure $factory): static
    {
        $this->assertKnownType(type: $type);

        $this->factories[$type][$name] = $factory;

        unset($this->resolved[$type][$name]);

        return $this;
    }

    private function resolve(string $type, ?string $name): object
    {
        $name ??= $this->configuredName(type: $type);

        if (isset($this->resolved[$type][$name])) {
            return $this->resolved[$type][$name];
        }

        if (! isset($this->factories[$type][$name])) {
            throw new InvalidArgumentException(
                "Chatom [{$type}] driver [{$name}] is not registered. ".
                'Available: '.$this->availableNames(type: $type).'. '.
                "Register it via ChatManager::extend('{$type}', '{$name}', ...) or fix chatom.drivers.{$type}.",
            );
        }

        return $this->resolved[$type][$name] = ($this->factories[$type][$name])($this->container);
    }

    private function configuredName(string $type): string
    {
        $name = $this->container->make('config')->get("chatom.drivers.{$type}");

        if (! is_string($name) || $name === '') {
            throw new InvalidArgumentException(
                "No chatom [{$type}] driver configured. Set chatom.drivers.{$type} to one of: ".
                $this->availableNames(type: $type).'.',
            );
        }

        return $name;
    }

    private function registerBuiltins(): void
    {
        $this->extend(
            type: 'broadcast',
            name: 'null',
            factory: static fn (): BroadcastDriver => new NullBroadcastDriver,
        );

        $this->extend(
            type: 'broadcast',
            name: 'echo',
            factory: static fn (): BroadcastDriver => new LaravelEchoBroadcastDriver,
        );

        $this->extend(
            type: 'broadcast',
            name: 'redis',
            factory: static fn (): BroadcastDriver => new RedisBroadcastDriver,
        );

        $this->extend(
            type: 'storage',
            name: 'null',
            factory: static fn (): StorageDriver => new NullStorageDriver,
        );

        $this->extend(
            type: 'storage',
            name: 'flysystem',
            factory: static fn (): StorageDriver => new FlysystemStorageDriver,
        );

        $this->extend(
            type: 'push',
            name: 'null',
            factory: static fn (): PushDriver => new NullPushDriver,
        );

        $this->extend(
            type: 'search',
            name: 'null',
            factory: static fn (): SearchDriver => new NullSearchDriver,
        );

        $this->extend(
            type: 'search',
            name: 'database',
            factory: static fn (Container $container): SearchDriver => new DatabaseSearchDriver(
                panels: $container->make(PanelRegistry::class),
                capabilities: $container->make(CapabilityRegistry::class),
            ),
        );

        $this->extend(
            type: 'presence',
            name: 'array',
            factory: static fn (): PresenceStore => new ArrayPresenceStore,
        );

        $this->extend(
            type: 'presence',
            name: 'cache',
            factory: static fn (Container $container): PresenceStore => new CachePresenceStore(
                cache: $container->make(CacheRepository::class),
            ),
        );

        $this->extend(
            type: 'presence',
            name: 'redis',
            factory: static fn (Container $container): PresenceStore => new RedisPresenceStore(
                redis: $container->make(RedisFactory::class),
            ),
        );
    }

    private function assertKnownType(string $type): void
    {
        if (! array_key_exists($type, self::TYPE_CONTRACTS)) {
            throw new InvalidArgumentException(
                "Unknown chatom driver type [{$type}]. Available: ".
                implode(', ', array_keys(self::TYPE_CONTRACTS)).'.',
            );
        }
    }

    private function availableNames(string $type): string
    {
        $names = array_keys($this->factories[$type] ?? []);

        return $names === [] ? '(none)' : implode(', ', $names);
    }
}
