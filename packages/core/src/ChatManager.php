<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Attributes\Spi;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Internal\Drivers\NullSearchDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Internal\Drivers\ArrayPresenceStore;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Storage\Contracts\DriverFactory;
use Chatom\Storage\Contracts\StorageDriver;
use Chatom\Storage\Internal\Drivers\NullStorageDriver;
use Closure;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Driver registry for chatom's swappable infrastructure (ADR-004), following
 * the Laravel Manager pattern used by Cache/Queue: a config-keyed name resolves
 * to a registered factory, and resolved instances are cached per type+name.
 *
 * Built-ins are the infrastructure-free defaults: null transports and the
 * in-memory presence store. Companion packages register echo, redis, flysystem,
 * database search, and cache presence via {@see extend()}. Resolving an unknown or
 * not-yet-registered name fails fast with a clear exception (F4) rather than
 * silently falling back — config flags mean what they say.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class ChatManager
{
    private const array TYPE_CONTRACTS = [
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
     * Resolved drivers for the current request or job, indexed by type then driver name.
     *
     * @var array<string, array<string, object>>
     */
    private array $resolved = [];

    public function __construct(
        private readonly DriverSettings $drivers,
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

        $plugin = $this->pluginFactory(type: $type, name: $name);

        if ($plugin !== null) {
            $driver = $this->container->make($plugin)->make($this->container, $name);
            $contract = self::TYPE_CONTRACTS[$type];

            if (! $driver instanceof $contract) {
                throw new InvalidArgumentException("Chatom [{$type}] driver [{$name}] from {$plugin} does not implement {$contract}.");
            }

            return $this->resolved[$type][$name] = $driver;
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

    /**
     * A plugin driver (PluginRegistrar::driver()) wins over extend() closures and built-ins of the same name.
     *
     * @return class-string<DriverFactory>|null
     */
    private function pluginFactory(string $type, string $name): ?string
    {
        if (! $this->container->bound(RuntimeDefinitions::class)) {
            return null;
        }

        /** @var class-string<DriverFactory>|null */
        return $this->container->make(RuntimeDefinitions::class)->plugins->driver($type, $name);
    }

    private function configuredName(string $type): string
    {
        $name = $this->drivers->for($type);

        if ($name === '') {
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
            type: 'storage',
            name: 'null',
            factory: static fn (): StorageDriver => new NullStorageDriver,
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
            type: 'presence',
            name: 'array',
            factory: static fn (): PresenceStore => new ArrayPresenceStore,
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
        $plugins = $this->container->bound(RuntimeDefinitions::class)
            ? array_keys($this->container->make(RuntimeDefinitions::class)->plugins->drivers[$type] ?? [])
            : [];
        $names = array_values(array_unique([...array_keys($this->factories[$type] ?? []), ...$plugins]));

        return $names === [] ? '(none)' : implode(', ', $names);
    }
}
