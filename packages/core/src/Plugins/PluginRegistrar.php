<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Agents\Data\AgentDefinition;
use Chatom\Attributes\Spi;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\EventFamily;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * Collects one plugin's declarations. Every argument is a class-string, a scalar or a readonly value object, so the
 * compiled graph survives the definitions cache round trip. The graph compiler validates everything at once.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class PluginRegistrar
{
    /** @var array<string, list<mixed>> */
    private array $declarations = [];

    public function __construct(public readonly string $plugin) {}

    /** @param class-string<ConfigSection> ...$sections */
    public function config(string ...$sections): self
    {
        return $this->add('config', ...$sections);
    }

    /** @param class-string<SchemaComponent> $component  built with the compiled config sections (`sections` argument) */
    public function schema(string $component): self
    {
        return $this->add('schema', $component);
    }

    public function stage(StageDefinition $stage): self
    {
        return $this->add('stages', $stage);
    }

    public function operation(OperationDefinition $operation): self
    {
        return $this->add('operations', $operation);
    }

    /** A channel type the host may still override under `chatom.channel_types.<key>`. */
    public function channelType(string $key, ChannelTypeDefinition $type): self
    {
        return $this->add('channelTypes', [$key, $type]);
    }

    /** @param class-string<ChatSpaceProvider> $provider */
    public function space(string $provider): self
    {
        return $this->add('spaces', $provider);
    }

    public function capability(CapabilityDefinition $capability): self
    {
        return $this->add('capabilities', $capability);
    }

    /**
     * @param  'storage'|'push'|'search'|'presence'|'broadcast'  $type
     * @param  class-string<DriverFactory>  $factory
     * @param  bool  $default  use this driver while the host keeps the core fallback of `chatom.drivers.<type>`
     */
    public function driver(string $type, string $name, string $factory, bool $default = false): self
    {
        return $this->add('drivers', [$type, $name, $factory, $default]);
    }

    /** Absolute path to a routes file; core loads it inside its API route group (RouteSettings). */
    public function routes(string $file): self
    {
        return $this->add('routes', $file);
    }

    /** @param class-string<Command> ...$commands */
    public function commands(string ...$commands): self
    {
        return $this->add('commands', ...$commands);
    }

    /** @param class-string<ProjectionRebuilder> $rebuilder */
    public function rebuilder(string $rebuilder): self
    {
        return $this->add('rebuilders', $rebuilder);
    }

    /** @param class-string<HealthCheck> $check */
    public function healthCheck(string $check): self
    {
        return $this->add('healthChecks', $check);
    }

    /** @param class-string<RetentionPruner> $pruner */
    public function pruner(string $pruner): self
    {
        return $this->add('pruners', $pruner);
    }

    /** @param class-string<MessagePurgeMember> $member */
    public function purgeMember(string $member): self
    {
        return $this->add('purgeMembers', $member);
    }

    /** @param class-string<OutboxConsumer> $consumer */
    public function outboxConsumer(string $consumer): self
    {
        return $this->add('outboxConsumers', $consumer);
    }

    /** @param class-string<MessageContributor> $contributor */
    public function messageContributor(string $contributor): self
    {
        return $this->add('messageContributors', $contributor);
    }

    /**
     * Default model of a space entity ('badge', 'badge_award', …), scaffolded by `chatom:make-space` as
     * "<Space><tableSuffix>"; an explicit `chatom.models.<key>` of the host wins.
     *
     * @param  class-string<Model>  $model
     */
    public function spaceEntity(string $key, string $tableSuffix, string $model): self
    {
        return $this->add('spaceEntities', [$key, $tableSuffix, $model]);
    }

    /**
     * Default model of `chatom.models.<key>` for an entity the plugin owns ('badge', …); an explicit
     * `chatom.models.<key>` of the host wins. The scaffold base model of `chatom:make-space` is spaceEntity().
     *
     * @param  class-string<Model>  $model
     */
    public function model(string $key, string $model): self
    {
        return $this->add('models', [$key, $model]);
    }

    /** A versioned document node: its codec, upgrade chain and interaction policy (PLUGIN_DUPLICATE_CONTRIBUTION on a taken slug). */
    public function agent(AgentDefinition $agent): self
    {
        return $this->add('agents', $agent);
    }

    public function node(NodeDefinition $node): self
    {
        return $this->add('nodes', $node);
    }

    public function eventFamily(EventFamily $family): self
    {
        return $this->add('eventFamilies', $family);
    }

    /** Telemetry label allowlist extension, e.g. ('failure_class', 'endpoint_disabled', …). */
    public function telemetryLabels(string $label, string ...$values): self
    {
        return $this->add('telemetryLabels', [$label, array_values($values)]);
    }

    /**
     * @internal Read by the plugin graph compiler.
     *
     * @return array<string, list<mixed>>
     */
    public function declarations(): array
    {
        return $this->declarations;
    }

    private function add(string $kind, mixed ...$values): self
    {
        foreach ($values as $value) {
            $this->declarations[$kind][] = $value;
        }

        return $this;
    }
}
