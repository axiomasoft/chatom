<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Agents\Data\AgentDefinition;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Audit\Data\AuditSinkDefinition;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\EventFamily;
use Chatom\Events\EventSubscription;
use Chatom\Events\Internal\IntegrationSubscriptionDelivery;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Contracts\MessagePurgeMemberV2;
use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * Collects one plugin's declarations. Every argument is a class-string, a scalar or a readonly value object, so the
 * compiled graph survives the definitions cache round trip. The graph compiler validates everything at once.
 *
 * @phpstan-type Declarations array{
 * config?: list<class-string<ConfigSection>>, schema?: list<class-string<SchemaComponent>>,
 * stages?: list<StageDefinition>, operations?: list<OperationDefinition>,
 * channelTypes?: list<array{string, ChannelTypeDefinition}>, channelActions?: list<class-string<GrantableAction>>, spaces?: list<class-string<ChatSpaceProvider>>,
 * capabilities?: list<CapabilityDefinition>, drivers?: list<array{string, string, class-string<DriverFactory>, bool}>,
 * routes?: list<string>, commands?: list<class-string<Command>>, rebuilders?: list<class-string<ProjectionRebuilder>>,
 * healthChecks?: list<class-string<HealthCheck>>, pruners?: list<class-string<RetentionPruner>>,
 * purgeMembers?: list<class-string>, outboxConsumers?: list<class-string<OutboxConsumer>>, deliveries?: list<DeliveryDefinition>, searchProjections?: list<\Chatom\Search\Data\SearchProjectionDefinition>, auditSinks?: list<\Chatom\Audit\Data\AuditSinkDefinition>,
 * messageContributors?: list<class-string<MessageContributor>|class-string<MessageViewContributor>>, messageFiles?: list<class-string<MessageFileSource>>, mediaProbes?: list<array{string, class-string<MediaProbe>}>, spaceEntities?: list<array{string, string, class-string<Model>}>,
 * models?: list<array{string, class-string<Model>}>, agents?: list<AgentDefinition>, nodes?: list<NodeDefinition>,
 * eventFamilies?: list<EventFamily>, eventSubscriptions?: list<EventSubscription>, telemetryLabels?: list<array{string, list<string>}>
 * }
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PluginRegistrar
{
    /** @var Declarations */
    private array $declarations = [];

    public function __construct(public readonly string $plugin) {}

    /** @param class-string<ConfigSection> ...$sections */
    public function config(string ...$sections): self
    {
        foreach ($sections as $value) {
            $this->declarations['config'][] = $value;
        }

        return $this;
    }

    /** @param class-string<SchemaComponent> $component  built with the compiled config sections (`sections` argument) */
    public function schema(string $component): self
    {
        $this->declarations['schema'][] = $component;

        return $this;
    }

    public function stage(StageDefinition $stage): self
    {
        $this->declarations['stages'][] = $stage;

        return $this;
    }

    public function operation(OperationDefinition $operation): self
    {
        $this->declarations['operations'][] = $operation;

        return $this;
    }

    /** A channel type the host may still override under `chatom.channel_types.<key>`. */
    public function channelType(string $key, ChannelTypeDefinition $type): self
    {
        $this->declarations['channelTypes'][] = [$key, $type];

        return $this;
    }

    /**
     * The plugin's own grantable actions, a string-backed enum. Its values become valid grant keys for every channel
     * type, including `chatom.channel_types.<type>.grants`; a value may not repeat a core or another plugin's action.
     *
     * @param  class-string<GrantableAction>  $actions
     */
    public function channelActions(string $actions): self
    {
        $this->declarations['channelActions'][] = $actions;

        return $this;
    }

    /** @param class-string<ChatSpaceProvider> $provider */
    public function space(string $provider): self
    {
        $this->declarations['spaces'][] = $provider;

        return $this;
    }

    public function capability(CapabilityDefinition $capability): self
    {
        $this->declarations['capabilities'][] = $capability;

        return $this;
    }

    /**
     * A second driver of the same kind and name is a compile error, whoever declares it; the host picks the name
     * with `chatom.drivers.<kind>`.
     *
     * @param  class-string<DriverFactory>  $factory
     * @param  bool  $default  use this driver while the host keeps the core fallback of `chatom.drivers.<kind>`
     */
    public function driver(DriverKind $kind, string $name, string $factory, bool $default = false): self
    {
        $this->declarations['drivers'][] = [$kind->value, $name, $factory, $default];

        return $this;
    }

    /** Absolute path to a routes file; core loads it inside its API route group (RouteSettings). */
    public function routes(string $file): self
    {
        $this->declarations['routes'][] = $file;

        return $this;
    }

    /** @param class-string<Command> ...$commands */
    public function commands(string ...$commands): self
    {
        foreach ($commands as $value) {
            $this->declarations['commands'][] = $value;
        }

        return $this;
    }

    /** @param class-string<ProjectionRebuilder> $rebuilder */
    public function rebuilder(string $rebuilder): self
    {
        $this->declarations['rebuilders'][] = $rebuilder;

        return $this;
    }

    /** @param class-string<HealthCheck> $check */
    public function healthCheck(string $check): self
    {
        $this->declarations['healthChecks'][] = $check;

        return $this;
    }

    /** @param class-string<RetentionPruner> $pruner */
    public function pruner(string $pruner): self
    {
        $this->declarations['pruners'][] = $pruner;

        return $this;
    }

    /** @deprecated Host-only model hook. Owners use purgeMemberV2().
     * @param  class-string<MessagePurgeMember>  $member
     */
    public function purgeMember(string $member): self
    {
        $this->declarations['purgeMembers'][] = $member;

        return $this;
    }

    /**
     * @param class-string<MessagePurgeMemberV2> $member */
    public function purgeMemberV2(string $member): self
    {
        $this->declarations['purgeMembers'][] = $member;

        return $this;
    }

    /** @param class-string<OutboxConsumer> $consumer */
    public function outboxConsumer(string $consumer): self
    {
        $this->declarations['outboxConsumers'][] = $consumer;

        return $this;
    }

    /** The declaration belongs to this plugin; its key must start with the plugin ID. */
    public function delivery(DeliveryDefinition $definition): self
    {
        $this->declarations['deliveries'][] = $definition;

        return $this;
    }

    /** Explicit opt-in; the query-only SearchDriver is never a projection sink. */
    public function searchProjection(SearchProjectionDefinition $definition): self
    {
        $this->declarations['searchProjections'][] = $definition;

        return $this;
    }

    /** Explicit required sink; legacy AuditRecorder alone cannot satisfy this contract. */
    public function auditSink(AuditSinkDefinition $definition): self
    {
        $this->declarations['auditSinks'][] = $definition;

        return $this;
    }

    /**
     * The probe of the uploads of one MediaKind. At most one probe per kind: a second one is a compile error.
     *
     * @param  class-string<MediaProbe>  $probe
     */
    public function mediaProbe(MediaKind $kind, string $probe): self
    {
        $this->declarations['mediaProbes'][] = [$kind->value, $probe];

        return $this;
    }

    /**
     * The provider of the files of messages (`MessageView::$attachments`). At most one plugin may register it:
     * a second provider is a compile error, the last one never wins.
     *
     * @param  class-string<MessageFileSource>  $source
     */
    public function messageFiles(string $source): self
    {
        $this->declarations['messageFiles'][] = $source;

        return $this;
    }

    /** @param class-string<MessageContributor>|class-string<MessageViewContributor> $contributor */
    public function messageContributor(string $contributor): self
    {
        $this->declarations['messageContributors'][] = $contributor;

        return $this;
    }

    /**
     * Default model of a space entity ('badge', 'badge_award', …), scaffolded by `chatom:make-space` as
     * "<Space><tableSuffix>"; an explicit `chatom.models.<key>` of the host wins.
     *
     * @param  class-string<Model>  $model
     */
    public function spaceEntity(string $key, string $tableSuffix, string $model): self
    {
        $this->declarations['spaceEntities'][] = [$key, $tableSuffix, $model];

        return $this;
    }

    /**
     * Default model of `chatom.models.<key>` for an entity the plugin owns ('badge', …); an explicit
     * `chatom.models.<key>` of the host wins. The scaffold base model of `chatom:make-space` is spaceEntity().
     *
     * @param  class-string<Model>  $model
     */
    public function model(string $key, string $model): self
    {
        $this->declarations['models'][] = [$key, $model];

        return $this;
    }

    /** A versioned document node: its codec, upgrade chain and interaction policy (PLUGIN_DUPLICATE_CONTRIBUTION on a taken slug). */
    public function agent(AgentDefinition $agent): self
    {
        $this->declarations['agents'][] = $agent;

        return $this;
    }

    public function node(NodeDefinition $node): self
    {
        $this->declarations['nodes'][] = $node;

        return $this;
    }

    public function eventFamily(EventFamily $family): self
    {
        $this->declarations['eventFamilies'][] = $family;

        return $this;
    }

    public function eventSubscription(EventSubscription $subscription): self
    {
        $this->declarations['eventSubscriptions'][] = $subscription;
        $this->delivery(new DeliveryDefinition($subscription->key, IntegrationSubscriptionDelivery::class, 1, [1]));

        return $this;
    }

    /** Telemetry label allowlist extension, e.g. ('failure_class', 'endpoint_disabled', …). */
    public function telemetryLabels(string $label, string ...$values): self
    {
        $this->declarations['telemetryLabels'][] = [$label, array_values($values)];

        return $this;
    }

    /**
     * @internal Read by the plugin graph compiler.
     *
     * @return array<string, list<mixed>>
     *
     * @phpstan-return Declarations
     */
    public function declarations(): array
    {
        return $this->declarations;
    }
}
