<?php

declare(strict_types=1);

namespace Chatom\Panels;

/**
 * A panel value object built fluently (Filament-style mutable builder, NOT
 * readonly): it carries one embedding's table map, model map, feature flags and
 * id strategy. A panel is the storage/isolation axis (D2/D3), strictly separate
 * from a channel type (the behaviour axis). Unset values fall back to the global
 * chatom config, so a panel only declares what it overrides.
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
    ) {}

    public function id(string $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function host(string $model): self
    {
        $this->hostModel = $model;

        return $this;
    }

    public function participants(string $model): self
    {
        $this->hasParticipants = true;
        $this->participantModel = $model;

        return $this;
    }

    public function withoutParticipants(): self
    {
        $this->hasParticipants = false;
        $this->participantModel = null;

        return $this;
    }

    public function channelType(string $type): self
    {
        $this->channelType = $type;

        return $this;
    }

    public function idStrategy(string $strategy): self
    {
        $this->idStrategy = $strategy;

        return $this;
    }

    public function tablePrefix(string $prefix): self
    {
        $this->tablePrefix = $prefix;

        return $this;
    }

    /**
     * @param  array<string, string>  $map  base entity key => physical table name
     */
    public function tables(array $map): self
    {
        $this->tableMap = $map;

        return $this;
    }

    /**
     * @param  array<string, class-string>  $map  entity key => model class
     */
    public function models(array $map): self
    {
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
        $this->driverMap[$kind] = $name;

        return $this;
    }

    /**
     * @param  array<string, string>  $map  driver kind => driver name
     */
    public function drivers(array $map): self
    {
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
        $this->allowedChannelTypes = $keys;

        return $this;
    }

    /**
     * @param  array<string, bool>  $flags
     */
    public function features(array $flags): self
    {
        $this->features = $flags;

        return $this;
    }

    public function feature(string $name, bool $on = true): self
    {
        $this->features[$name] = $on;

        return $this;
    }

    /**
     * @param  array<int, class-string>  $pipes  extra MessagePipe classes
     */
    public function pipes(array $pipes): self
    {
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
        $this->pipelineOverride = $pipes;

        return $this;
    }

    public function setting(string $key, mixed $value): self
    {
        $this->settings[$key] = $value;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function settings(array $values): self
    {
        $this->settings = [...$this->settings, ...$values];

        return $this;
    }

    public function resource(string $resource): self
    {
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
     */
    public function table(string $base): string
    {
        return $this->tableMap[$base]
            ?? ($this->tablePrefix !== null
                ? "{$this->tablePrefix}_{$base}"
                : config("chatom.table_names.{$base}"));
    }

    /**
     * Resolve the model class bound to an entity key: panel map wins, else the
     * global default model (swappable per D3).
     *
     * @return class-string
     */
    public function model(string $entity): string
    {
        return $this->modelMap[$entity] ?? config("chatom.models.{$entity}");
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
     * AttachmentService). A 'search' override is read by SearchService where a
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
     * the global default.
     */
    public function idStrategyKey(): string
    {
        return $this->idStrategy ?? config('chatom.ids.default');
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
