<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Internal\Pipeline\SendMessagePipeline;
use Chatom\Operations\Internal\Services\FingerprintVersions;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Exceptions\SharedStorageException;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;

/**
 * Pure config → RuntimeDefinitions compiler (D05/D06). No database, no network,
 * no closures: the input is the `chatom` config array (config-cache safe) plus
 * provider FQCNs already listed there.
 */
final class ConfigurationCompiler
{
    /**
     * Closed top-level keys of `config/chatom.php`. A key without a vendor
     * namespace (no `.`) that is not in this list fails closed (CH-205).
     *
     * @var list<string>
     */
    public const array CORE_KEYS = [
        'route',
        'actors',
        'table_names',
        'models',
        'ids',
        'drivers',
        'presence',
        'pagination',
        'spaces',
        'default_space',
        'migrations',
        'extra_data',
        'messages',
        'content_filters',
        'pipeline',
        'channel_types',
        'nodes',
        'idempotency',
        'operations',
    ];

    /**
     * @param  list<string>  $providedFeatures
     * @param  array<string, mixed>  $config
     */
    public static function compile(array $config, array $providedFeatures = []): RuntimeDefinitions
    {
        self::assertCoreKeys($config);
        FingerprintVersions::assertSupported(FingerprintVersions::CURRENT);

        $tableNames = self::stringMap($config['table_names'] ?? null, 'table_names');
        $models = self::stringMap($config['models'] ?? null, 'models');
        $drivers = self::stringMap($config['drivers'] ?? null, 'drivers');
        $ids = is_array($config['ids'] ?? null) ? $config['ids'] : [];
        $strategies = self::stringMap($ids['strategies'] ?? null, 'ids.strategies');
        $defaultIdStrategy = is_string($ids['default'] ?? null) ? $ids['default'] : '';

        if ($defaultIdStrategy === '' || ! array_key_exists($defaultIdStrategy, $strategies)) {
            throw InvalidConfigurationException::forMessage(
                "Unknown default id strategy [{$defaultIdStrategy}].",
            );
        }

        foreach ($tableNames as $key => $name) {
            self::assertSqlIdentifier($name, "table_names.{$key}");
        }

        foreach ($models as $key => $class) {
            if ($key === 'outbox'
                && ! class_exists($class)) {
                continue;
            }

            self::assertExistingClass($class, "models.{$key}");
        }

        foreach ($strategies as $key => $class) {
            self::assertClass($class, IdStrategy::class, "ids.strategies.{$key}");
        }

        /** @var array<string, array<string, mixed>> $channelTypeConfig */
        $channelTypeConfig = is_array($config['channel_types'] ?? null) ? $config['channel_types'] : [];
        $channelTypes = ChannelTypeRegistry::fromConfig($channelTypeConfig);
        self::assertPipes(
            pipes: self::pipelinePipes($config),
            key: 'pipeline.send_message',
        );
        SendMessagePipeline::assertMandatoryStages(self::pipelinePipes($config));

        foreach ($channelTypes->all() as $type => $definition) {
            self::assertPipes($definition->extraPipes, "channel_types.{$type}.extra_pipes");
        }

        /** @var array<string, array<string, mixed>> $extensionConfig */
        $extensionConfig = is_array($config['nodes'] ?? null) ? $config['nodes'] : [];
        $nodes = ExtensionRegistry::fromConfig($extensionConfig);

        $spaces = self::compileSpaces(
            config: $config,
            tableNames: $tableNames,
            models: $models,
            defaultIdStrategy: $defaultIdStrategy,
            channelTypes: $channelTypes,
            providedFeatures: $providedFeatures,
        );

        $capabilities = CapabilityCompiler::compile(
            spaces: $spaces,
            nodes: $nodes,
            config: $config,
        );

        $digest = self::digest([
            'table_names' => $tableNames,
            'models' => $models,
            'ids' => ['default' => $defaultIdStrategy, 'strategies' => $strategies],
            'drivers' => $drivers,
            'pipeline' => self::pipelinePipes($config),
            'channel_types' => array_keys($channelTypes->all()),
            'nodes' => array_keys($nodes->all()),
            'spaces' => self::spaceDigest($spaces->all()),
            'capabilities' => self::capabilityDigest($capabilities),
        ]);

        return new RuntimeDefinitions(
            spaces: $spaces,
            channelTypes: $channelTypes,
            nodes: $nodes,
            capabilities: $capabilities,
            drivers: $drivers,
            digest: $digest,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function assertCoreKeys(array $config): void
    {
        foreach (array_keys($config) as $key) {
            $name = (string) $key;

            if (in_array($name, self::CORE_KEYS, true)) {
                continue;
            }

            if (str_contains($name, '.')) {
                continue;
            }

            throw InvalidConfigurationException::forMessage(
                "Unknown chatom core config key [{$name}]. Namespaced extension keys must contain a '.' (vendor.capability).",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $tableNames
     * @param  array<string, string>  $models
     * @param  list<string>  $providedFeatures
     */
    private static function compileSpaces(
        array $config,
        array $tableNames,
        array $models,
        string $defaultIdStrategy,
        ChannelTypeRegistry $channelTypes,
        array $providedFeatures,
    ): SpaceRegistry {
        $defaultClass = $config['default_space'] ?? null;

        if (! is_string($defaultClass) || $defaultClass === '') {
            throw InvalidConfigurationException::forMessage('chatom.default_space must be a ChatSpaceProvider FQCN.');
        }

        self::assertClass($defaultClass, ChatSpaceProvider::class, 'default_space');

        /** @var array<int, mixed> $providerClasses */
        $providerClasses = is_array($config['spaces'] ?? null) ? $config['spaces'] : [];

        $builders = [];
        $register = static function (string $class) use (&$builders): void {
            /** @var class-string<ChatSpaceProvider> $class */
            $provider = new $class;
            $built = $provider->resolve();
            $id = $built->getId();

            if ($id === '') {
                throw InvalidConfigurationException::forMessage("Space provider [{$class}] did not set an id.");
            }

            if (array_key_exists($id, $builders)) {
                throw InvalidConfigurationException::forMessage("Duplicate space id [{$id}].");
            }

            $builders[$id] = $built;
        };

        $register($defaultClass);

        foreach ($providerClasses as $class) {
            if (! is_string($class) || $class === '') {
                throw InvalidConfigurationException::forMessage('chatom.spaces must be a list of ChatSpaceProvider FQCNs.');
            }

            if ($class === $defaultClass) {
                continue;
            }

            self::assertClass($class, ChatSpaceProvider::class, 'spaces');
            $register($class);
        }

        $frozen = [];

        foreach ($builders as $id => $builder) {
            if (! in_array('attachments', $providedFeatures, true) && ! $builder->featureIsSet('attachments')) {
                $builder->feature('attachments', false);
            }

            $prefix = $builder->tablePrefixValue();

            if ($prefix !== null) {
                self::assertSqlIdentifier($prefix, "spaces.{$id}.tablePrefix");
            }

            $materialized = $builder->materialize(
                tableNames: $tableNames,
                models: $models,
                defaultIdStrategy: $defaultIdStrategy,
                defaultConnection: self::defaultConnection(),
            );

            foreach ($tableNames as $key => $unused) {
                self::assertSqlIdentifier($materialized->table($key), "spaces.{$id}.tables.{$key}");
            }

            self::assertPipes($materialized->extraPipes(), "spaces.{$id}.pipes");
            $override = $materialized->pipelineOverride();

            if ($override !== null) {
                self::assertPipes($override, "spaces.{$id}.pipeline");
                SendMessagePipeline::assertMandatoryStages($override, "spaces.{$id}.pipeline");
            }

            $allowed = $materialized->allowedChannelTypes();

            if ($allowed !== null) {
                foreach ($allowed as $type) {
                    if (! $channelTypes->has($type)) {
                        throw InvalidConfigurationException::forMessage(
                            "Space [{$id}] allows unknown channel type [{$type}].",
                        );
                    }
                }
            }

            if (! $channelTypes->has($materialized->channelTypeKey())) {
                throw InvalidConfigurationException::forMessage(
                    "Space [{$id}] uses unknown channel type [{$materialized->channelTypeKey()}].",
                );
            }

            $frozen[$id] = $materialized;
        }

        self::assertStorageIsolation($frozen);

        $registry = new SpaceRegistry;

        foreach ($frozen as $space) {
            $registry->register($space);
        }

        return $registry;
    }

    /**
     * @param  array<string, Space>  $spaces
     */
    private static function assertStorageIsolation(array $spaces): void
    {
        $owners = [];

        foreach ($spaces as $id => $space) {
            $fingerprint = $space->storageFingerprint();
            $aliasOf = $space->aliasOfId();

            if ($aliasOf !== null) {
                if (! array_key_exists($aliasOf, $spaces)) {
                    throw InvalidConfigurationException::forMessage(
                        "Space [{$id}] aliases unknown space [{$aliasOf}].",
                    );
                }

                $target = $spaces[$aliasOf];

                if ($target->storageFingerprint() !== $fingerprint) {
                    throw InvalidConfigurationException::forMessage(
                        "Space [{$id}] aliases [{$aliasOf}] but does not share its storage identity.",
                    );
                }

                continue;
            }

            if (array_key_exists($fingerprint, $owners)) {
                throw SharedStorageException::forMessage(
                    "Space [{$id}] shares storage with [{$owners[$fingerprint]}]; name it as an alias with aliasOf() or give it dedicated tables or a distinct connection.",
                );
            }

            $owners[$fingerprint] = $id;
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function capabilityDigest(CapabilityRegistry $capabilities): array
    {
        $out = [];

        foreach ($capabilities->all() as $spaceId => $spaceCapabilities) {
            $states = [];

            foreach ($spaceCapabilities->all() as $name => $state) {
                $states[$name] = $state->value;
            }

            ksort($states);
            $out[$spaceId] = $states;
        }

        ksort($out);

        return $out;
    }

    /**
     * @param  array<string, Space>  $spaces
     * @return array<string, array<string, mixed>>
     */
    private static function spaceDigest(array $spaces): array
    {
        $out = [];

        foreach ($spaces as $id => $space) {
            $storage = $space->storageIdentity();
            $out[$id] = [
                'alias_of' => $space->aliasOfId(),
                'channel_type' => $space->channelTypeKey(),
                'connection' => $storage['connection'],
                'id_strategy' => $space->idStrategyKey(),
                'tables' => [
                    'channels' => $storage['channels'],
                    'members' => $storage['members'],
                    'messages' => $storage['messages'],
                ],
            ];
        }

        ksort($out);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<int, class-string>
     */
    private static function pipelinePipes(array $config): array
    {
        $pipeline = is_array($config['pipeline'] ?? null) ? $config['pipeline'] : [];
        $pipes = $pipeline['send_message'] ?? [];

        return is_array($pipes) ? $pipes : [];
    }

    /**
     * @param  array<int, mixed>  $pipes
     */
    private static function assertPipes(array $pipes, string $key): void
    {
        foreach ($pipes as $pipe) {
            if (! is_string($pipe) || $pipe === '') {
                throw InvalidConfigurationException::forMessage("{$key} must be a list of MessagePipe FQCNs.");
            }

            self::assertClass($pipe, MessagePipe::class, $key);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw InvalidConfigurationException::forMessage("{$key} must be a string map.");
        }

        $out = [];

        foreach ($value as $mapKey => $mapValue) {
            if (! is_string($mapKey) || $mapKey === '' || ! is_string($mapValue) || $mapValue === '') {
                throw InvalidConfigurationException::forMessage("{$key} must be a string map.");
            }

            $out[$mapKey] = $mapValue;
        }

        return $out;
    }

    private static function assertExistingClass(string $class, string $key): void
    {
        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
            throw InvalidConfigurationException::forMessage("{$key} names unknown class [{$class}].");
        }
    }

    /**
     * @param  class-string  $parent
     */
    private static function assertClass(string $class, string $parent, string $key): void
    {
        self::assertExistingClass($class, $key);

        if (! is_a($class, $parent, true)) {
            throw InvalidConfigurationException::forMessage(
                "{$key} class [{$class}] must implement or extend {$parent}.",
            );
        }
    }

    private static function defaultConnection(): string
    {
        $name = config('database.default');

        if (! is_string($name) || $name === '') {
            throw InvalidConfigurationException::forMessage(
                'database.default must be a non-empty connection name.',
            );
        }

        return $name;
    }

    public static function assertSqlIdentifier(string $name, string $key): void
    {
        if (strlen($name) > 63 || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) !== 1) {
            throw InvalidConfigurationException::forMessage(
                "{$key} [{$name}] is not a valid SQL identifier (letters, digits, underscore; max 63).",
            );
        }
    }

    /**
     * @param  array<int|string, mixed>  $payload
     */
    private static function digest(array $payload): string
    {
        return hash('sha256', json_encode(
            self::canonicalize($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @return array<int|string, mixed>
     */
    private static function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalize($item);
            }
        }

        ksort($value);

        return $value;
    }
}
