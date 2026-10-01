<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Chatom\Configuration\Internal\Settings\SpaceProviders;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Services\FingerprintVersions;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaSpaces;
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
     * Build stage 2 registries from compiled sections, without opening a database.
     *
     * @param  list<SchemaComponent>  $components
     */
    public static function build(CompiledSections $sections, CompileContext $context, array $components = []): RuntimeDefinitions
    {
        FingerprintVersions::assertSupported(FingerprintVersions::CURRENT);
        $storage = $sections->get(StorageSettings::class);
        $ids = $sections->get(IdStrategySettings::class);
        $providers = $sections->get(SpaceProviders::class);
        $channelTypes = $sections->get(ChannelTypeRegistry::class);
        $nodes = $sections->get(ExtensionRegistry::class);
        $spaces = self::compileSpaces(
            providers: $providers,
            storage: $storage,
            ids: $ids,
            channelTypes: $channelTypes,
            context: $context,
            sections: $sections,
            schemaActive: $components !== [],
        );
        $capabilities = CapabilityCompiler::compile(
            spaces: $spaces,
            nodes: $nodes,
            config: ['models' => $storage->models, 'table_names' => $storage->tables],
        );
        $contributed = $context->stages;
        foreach ($spaces->all() as $space) {
            array_push($contributed, ...$space->stages());
        }
        $pipelines = (new PipelineCompiler)->compile(
            operations: CoreOperations::definitions(),
            contributed: $contributed,
            capabilities: array_map(static fn (Capability $capability): string => $capability->value, Capability::cases()),
            unsafeReplacements: $context->unsafePipelineReplacements,
        );

        // An empty registry keeps the legacy storage checks and table maps; the schema compiles only with components.
        if ($components === []) {
            $compiledSchema = new CompiledSchema(components: [], spaces: [], applicable: []);
        } else {
            [$schemaSpaces, $problems] = SchemaSpaces::from($spaces->all(), $context->connectionPrefixes);

            if ($problems !== []) {
                throw InvalidSchemaException::fromProblems($problems);
            }
            $compiledSchema = (new SchemaCompiler)->compile($components, $schemaSpaces, $context->connectionIdentities);
        }
        $digest = self::digest([
            'settings' => (new DefinitionsCodec)->encode($sections->settings),
            'spaces' => self::spaceDigest($spaces->all()),
            'capabilities' => self::capabilityDigest($capabilities),
            'pipelines' => (new DefinitionsCodec)->encode($pipelines),
            'compiled_schema' => (new DefinitionsCodec)->encode($compiledSchema),
        ]);

        return new RuntimeDefinitions(
            settings: $sections->settings,
            spaces: $spaces,
            capabilities: $capabilities,
            digest: $digest,
            schema: $sections->schema,
            unsafePaths: $sections->unsafePaths,
            pipelines: $pipelines,
            compiledSchema: $compiledSchema,
        );
    }

    private static function compileSpaces(
        SpaceProviders $providers,
        StorageSettings $storage,
        IdStrategySettings $ids,
        ChannelTypeRegistry $channelTypes,
        CompileContext $context,
        CompiledSections $sections,
        bool $schemaActive = false,
    ): SpaceRegistry {
        $defaultClass = $providers->default;
        $providerClasses = $providers->providers;
        $builders = [];
        $register = static function (string $class) use (&$builders, $sections): void {
            /** @var class-string<ChatSpaceProvider> $class */
            $provider = new $class;
            $built = $provider->resolve($sections);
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
            if ($class === $defaultClass) {
                continue;
            }

            $register($class);
        }

        self::assertSpaceSettings($builders);

        $frozen = [];
        $providedFeatures = $context->providedFeatures;

        foreach ($builders as $id => $builder) {
            if (! in_array('attachments', $providedFeatures, true) && ! $builder->featureIsSet('attachments')) {
                $builder->feature('attachments', false);
            }

            // An alias owns no tables of its own: it names the storage of its target, so it takes the target's prefix.
            $aliasOf = $builder->aliasOfId();

            if ($aliasOf !== null && $builder->tablePrefixValue() === null && ! $builder->hasOwnTables() && isset($builders[$aliasOf])) {
                $inherited = $builders[$aliasOf]->tablePrefixValue() ?? ($aliasOf === 'default' ? 'chatom' : null);

                if ($inherited !== null) {
                    $builder->tablePrefix($inherited);
                }
            }

            $prefix = $builder->tablePrefixValue();

            if ($prefix !== null) {
                self::assertSqlIdentifier($prefix, "spaces.{$id}.tablePrefix");
            }

            $materialized = $builder->materialize(
                tableNames: $storage->tables,
                models: $storage->models,
                defaultIdStrategy: $ids->default->value,
                defaultConnection: $context->defaultConnection,
                defaultMemberModel: $sections->get(ActorSettings::class)->userModel,
            );

            foreach ($storage->tables as $key => $unused) {
                self::assertSqlIdentifier($materialized->table($key), "spaces.{$id}.tables.{$key}");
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

        self::assertStorageIsolation($frozen, $schemaActive);

        return new SpaceRegistry($frozen);
    }

    /** @param array<string, Space> $spaces */
    private static function assertSpaceSettings(array $spaces): void
    {
        $journal = new CompileJournal;
        foreach ($spaces as $id => $space) {
            foreach (['messages.max_length' => [1, 100_000], 'slow_mode' => [0, 86_400]] as $key => [$min, $max]) {
                $value = $space->settingValue($key);

                if ($value === null) {
                    continue;
                }
                $path = "spaces.{$id}.settings.{$key}";

                if (! is_int($value)) {
                    $journal->problem($path, 'must be an integer, got '.get_debug_type($value));
                } elseif ($value < $min || $value > $max) {
                    $journal->problem($path, "must be between {$min} and {$max}, got {$value}");
                }
            }
        }
        $problems = $journal->problems();

        if ($problems !== []) {
            throw InvalidConfigurationException::fromProblems($problems);
        }
    }

    /**
     * @param  array<string, Space>  $spaces
     */
    private static function assertStorageIsolation(array $spaces, bool $schemaActive): void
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

            // With active schema components StorageCollisionDetector owns the table-collision check.
            if (! $schemaActive && array_key_exists($fingerprint, $owners)) {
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
