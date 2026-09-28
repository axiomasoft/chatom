<?php

declare(strict_types=1);

namespace Chatom\Spaces;

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Spaces\Internal\Services\PanelStorage;

/**
 * A panel value object built fluently (Filament-style mutable builder, NOT
 * readonly): it carries one embedding's table map, model map, feature flags and
 * id strategy. A panel is the storage/isolation axis (D2/D3), strictly separate
 * from a channel type (the behaviour axis). Unset values fall back to the global
 * chatom config, so a panel only declares what it overrides.
 *
 * Compiler input stays mutable. `materialize()` returns a frozen clone whose
 * table/model/id-strategy getters no longer read live config (D05).
 */
final class Panel
{
    /**
     * @param  array<string, string>  $tableMap  base entity key => physical table name
     * @param  array<string, class-string>  $modelMap  entity key => model class
     * @param  array<string, bool>  $features  feature flag overrides
     * @param  array<int, class-string>  $extraPipes  extra MessagePipe classes for the send pipeline
     * @param  array<int, class-string>|null  $pipelineOverride  full replacement for the global base send pipeline
     * @param  array<string, mixed>  $settings  per-panel setting overrides (scalars/arrays only)
     * @param  array<string, class-string>  $policyMap  entity key (channel|message) => policy class
     * @param  array<string, string>  $driverMap  driver kind (broadcast|push) => driver name
     * @param  array<int, string>|null  $allowedChannelTypes  channel-type keys this panel allows, or null for all
     */
    public function __construct(
        private string $id = '',
        private ?string $hostModel = null,
        private bool $hasParticipants = true,
        private ?string $participantModel = null,
        private string $channelType = 'messaging',
        private ?string $idStrategy = null,
        private ?string $tablePrefix = null,
        private array $tableMap = [],
        private array $modelMap = [],
        private array $features = [],
        private array $extraPipes = [],
        private ?array $pipelineOverride = null,
        private array $settings = [],
        private array $policyMap = [],
        private array $driverMap = [],
        private ?array $allowedChannelTypes = null,
        private ?string $resource = null,
        private ?string $aliasOf = null,
        private ?string $connection = null,
        private bool $frozen = false,
    ) {}

    public function id(string $id): self
    {
        $this->assertMutable();
        $this->id = $id;

        return $this;
    }

    public function host(string $model): self
    {
        $this->assertMutable();
        $this->hostModel = $model;

        return $this;
    }

    public function participants(string $model): self
    {
        $this->assertMutable();
        $this->hasParticipants = true;
        $this->participantModel = $model;

        return $this;
    }

    public function withoutParticipants(): self
    {
        $this->assertMutable();
        $this->hasParticipants = false;
        $this->participantModel = null;

        return $this;
    }

    public function channelType(string $type): self
    {
        $this->assertMutable();
        $this->channelType = $type;

        return $this;
    }

    public function idStrategy(string $strategy): self
    {
        $this->assertMutable();
        $this->idStrategy = $strategy;

        return $this;
    }

    public function tablePrefix(string $prefix): self
    {
        $this->assertMutable();
        $this->tablePrefix = $prefix;

        return $this;
    }

    /**
     * Declare this panel id as an explicit alias of another panel's storage
     * boundary (D06). Implicit sharing of tables is rejected at compile time.
     */
    public function aliasOf(string $panelId): self
    {
        $this->assertMutable();
        $this->aliasOf = $panelId;

        return $this;
    }

    /**
     * Name the Laravel database connection this panel's atomic writes use.
     * Unset builders fall back to `database.default`; frozen copies never do.
     */
    public function connection(string $name): self
    {
        $this->assertMutable();
        $this->connection = $name;

        return $this;
    }

    /**
     * @param  array<string, string>  $map  base entity key => physical table name
     */
    public function tables(array $map): self
    {
        $this->assertMutable();
        $this->tableMap = $map;

        return $this;
    }

    /**
     * @param  array<string, class-string>  $map  entity key => model class
     */
    public function models(array $map): self
    {
        $this->assertMutable();
        $this->modelMap = $map;

        return $this;
    }

    /**
     * Override the authorization policy for this panel's channels and/or messages
     * (custom logic on top of the channel-type grants). Keys are entity keys
     * ('channel'|'message'); each class must extend the matching default policy.
     *
     * @param  array<string, class-string>  $map  entity key => policy class
     */
    public function policies(array $map): self
    {
        $this->assertMutable();
        $this->policyMap = $map;

        return $this;
    }

    /**
     * Override the infrastructure driver of a kind for this panel (panel-override
     * ?? global): the named driver is used instead of the configured default. Only
     * 'broadcast' and 'push' are wired to a consumer today; other kinds are stored
     * as declarative data until a consumer reads them.
     */
    public function driver(string $kind, string $name): self
    {
        $this->assertMutable();
        $this->driverMap[$kind] = $name;

        return $this;
    }

    /**
     * @param  array<string, string>  $map  driver kind => driver name
     */
    public function drivers(array $map): self
    {
        $this->assertMutable();
        $this->driverMap = [...$this->driverMap, ...$map];

        return $this;
    }

    /**
     * Restrict the channel types this panel may create to the given keys; any
     * other type is rejected by ChannelService::create(). Unset (null) allows
     * every registered type (panel-override ?? global).
     *
     * @param  array<int, string>  $keys
     */
    public function channelTypes(array $keys): self
    {
        $this->assertMutable();
        $this->allowedChannelTypes = $keys;

        return $this;
    }

    /**
     * @param  array<string, bool>  $flags
     */
    public function features(array $flags): self
    {
        $this->assertMutable();
        $this->features = $flags;

        return $this;
    }

    public function feature(string $name, bool $on = true): self
    {
        $this->assertMutable();
        $this->features[$name] = $on;

        return $this;
    }

    public function featureIsSet(string $name): bool
    {
        return array_key_exists($name, $this->features);
    }

    /**
     * @param  array<int, class-string>  $pipes  extra MessagePipe classes
     */
    public function pipes(array $pipes): self
    {
        $this->assertMutable();
        $this->extraPipes = $pipes;

        return $this;
    }

    /**
     * Fully replace the global base send pipeline for this panel. The channel
     * type's extraPipes and the panel's own extraPipes still append on top.
     *
     * @param  array<int, class-string>  $pipes
     */
    public function pipeline(array $pipes): self
    {
        $this->assertMutable();
        $this->pipelineOverride = $pipes;

        return $this;
    }

    public function setting(string $key, mixed $value): self
    {
        $this->assertMutable();
        $this->settings[$key] = $value;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function settings(array $values): self
    {
        $this->assertMutable();
        $this->settings = [...$this->settings, ...$values];

        return $this;
    }

    public function resource(string $resource): self
    {
        $this->assertMutable();
        $this->resource = $resource;

        return $this;
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * The explicit table prefix for this panel, or null when none was set (the
     * panel then relies on an explicit table map or the global defaults).
     */
    public function tablePrefixValue(): ?string
    {
        return $this->tablePrefix;
    }

    /**
     * Whether this panel writes to its own per-panel tables rather than the
     * shared default-panel schema: it carries a prefix or an explicit table map.
     */
    public function hasOwnTables(): bool
    {
        return $this->tablePrefix !== null || $this->tableMap !== [];
    }

    /**
     * Resolve a physical table name for a base entity key: explicit map wins,
     * then a panel prefix ("{prefix}_{base}"), else the global default table.
     * Frozen copies never read live config.
     */
    public function table(string $base): string
    {
        if (array_key_exists($base, $this->tableMap)) {
            return $this->tableMap[$base];
        }

        if ($this->tablePrefix !== null) {
            return "{$this->tablePrefix}_{$base}";
        }

        if ($this->frozen) {
            throw new FrozenDefinitionException(
                "Compiled panel [{$this->id}] has no table for [{$base}].",
            );
        }

        return config("chatom.table_names.{$base}");
    }

    /**
     * Resolve the model class bound to an entity key: panel map wins, else the
     * global default model (swappable per D3). Frozen copies never read live config.
     *
     * @return class-string
     */
    public function model(string $entity): string
    {
        if (array_key_exists($entity, $this->modelMap)) {
            return $this->modelMap[$entity];
        }

        if ($this->frozen) {
            throw new FrozenDefinitionException(
                "Compiled panel [{$this->id}] has no model for [{$entity}].",
            );
        }

        return config("chatom.models.{$entity}");
    }

    /**
     * The policy class this panel overrides for an entity key ('channel'|'message'),
     * or null when the panel keeps the default policy (panel-override ?? global).
     *
     * @return class-string|null
     */
    public function policyFor(string $entity): ?string
    {
        return $this->policyMap[$entity] ?? null;
    }

    /**
     * The driver name this panel overrides for an infrastructure kind, or null
     * when the panel keeps the configured default (panel-override ?? global) so
     * the ChatManager resolves chatom.drivers.{kind}.
     *
     * Reality (F4): the 'broadcast', 'push' and 'storage' overrides are wired to a
     * consumer (BroadcastMessage + BroadcastDomainEvents, NotifyOfflineMembers,
     * a companion service). A 'search' override is read by SearchService where a
     * search driver is configured; with the Null search driver it is inert.
     */
    public function driverOverride(string $kind): ?string
    {
        return $this->driverMap[$kind] ?? null;
    }

    /**
     * The channel-type keys this panel restricts creation to, or null when every
     * registered type is allowed (panel-override ?? global). This is an extra scope
     * on top of the channel-type existence check; the internal 'direct' type is not
     * subject to it (direct() is a dedicated special-type API).
     *
     * @return array<int, string>|null
     */
    public function allowedChannelTypes(): ?array
    {
        return $this->allowedChannelTypes;
    }

    /**
     * The id strategy key for this panel (uuid7|ulid|bigint), falling back to
     * the global default. Frozen copies never read live config.
     */
    public function idStrategyKey(): string
    {
        if ($this->idStrategy !== null) {
            return $this->idStrategy;
        }

        if ($this->frozen) {
            throw new FrozenDefinitionException(
                "Compiled panel [{$this->id}] has no id strategy.",
            );
        }

        return config('chatom.ids.default');
    }

    public function aliasOfId(): ?string
    {
        return $this->aliasOf;
    }

    /**
     * The named connection for this panel's storage boundary. Frozen copies
     * never read live `database.default`.
     */
    public function connectionName(): string
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        if ($this->frozen) {
            throw new FrozenDefinitionException(
                "Compiled panel [{$this->id}] has no database connection.",
            );
        }

        return (string) config('database.default');
    }

    /**
     * Compiled connection + conversation tables. Aliases must match this
     * identity; independent panels may not.
     */
    public function storage(): PanelStorage
    {
        return new PanelStorage(
            connection: $this->connectionName(),
            channels: $this->table('channels'),
            members: $this->table('members'),
            messages: $this->table('messages'),
        );
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }

    /**
     * Physical storage identity used to detect implicit shared tables (D06).
     * Includes the named connection so two dedicated databases with overlapping
     * table names remain independent.
     */
    public function storageFingerprint(): string
    {
        return $this->storage()->fingerprint();
    }

    /**
     * Return a frozen clone with table/model/id-strategy values resolved from the
     * compiled config maps so later config() mutation cannot change the snapshot.
     *
     * @param  array<string, string>  $tableNames
     * @param  array<string, class-string>  $models
     */
    public function materialize(
        array $tableNames,
        array $models,
        string $defaultIdStrategy,
        string $defaultConnection,
    ): self {
        $copy = clone $this;
        $copy->frozen = false;

        foreach ($tableNames as $key => $name) {
            if (array_key_exists($key, $copy->tableMap)) {
                continue;
            }

            if ($copy->tablePrefix !== null) {
                $copy->tableMap[$key] = "{$copy->tablePrefix}_{$key}";

                continue;
            }

            // A panel that already owns its channels table must not inherit the
            // default receipt table when the global map gains `receipts` (D19).
            $channels = $copy->tableMap['channels'] ?? null;

            if ($key === 'receipts' && is_string($channels) && str_ends_with($channels, '_channels')) {
                $copy->tableMap[$key] = substr($channels, 0, -strlen('_channels')).'_receipts';

                continue;
            }

            $copy->tableMap[$key] = $name;
        }

        foreach ($models as $key => $class) {
            $copy->modelMap[$key] ??= $class;
        }

        $copy->idStrategy ??= $defaultIdStrategy;
        $copy->connection ??= $defaultConnection;
        $copy->frozen = true;

        return $copy;
    }

    private function assertMutable(): void
    {
        if ($this->frozen) {
            throw new FrozenDefinitionException(
                "Compiled panel [{$this->id}] is frozen and cannot be mutated.",
            );
        }
    }

    /**
     * Whether a feature is enabled for this panel. Panel-level overrides win
     * over the per-feature defaults.
     */
    public function featureEnabled(string $name): bool
    {
        if (array_key_exists($name, $this->features)) {
            return $this->features[$name];
        }

        return match ($name) {
            'participants' => $this->hasParticipants,
            'reactions', 'attachments', 'pins', 'reads', 'extra_data' => true,
            'threads', 'mixed_participants' => false,
            default => false,
        };
    }

    /**
     * The participant model for this panel, or null when participants are
     * disabled. Defaults to the application's user model.
     */
    public function participantModel(): ?string
    {
        if (! $this->hasParticipants) {
            return null;
        }

        return $this->participantModel ?? config('auth.providers.users.model');
    }

    public function channelTypeKey(): string
    {
        return $this->channelType;
    }

    /**
     * @return array<int, class-string>
     */
    public function extraPipes(): array
    {
        return $this->extraPipes;
    }

    /**
     * The panel's full replacement for the global base send pipeline, or null
     * when the panel only appends extra pipes (panel-override ?? global).
     *
     * @return array<int, class-string>|null
     */
    public function pipelineOverride(): ?array
    {
        return $this->pipelineOverride;
    }

    /**
     * Resolve a per-panel setting by dotted key (without the "chatom." prefix):
     * a panel override wins, else the global chatom config, else the default.
     */
    public function settingValue(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? config("chatom.{$key}", $default);
    }

    public function hostModel(): ?string
    {
        return $this->hostModel;
    }

    public function resourceClass(): ?string
    {
        return $this->resource;
    }
}
