<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Internal\MediaProbes;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * The one read path of core consumers to plugin contributions: class names come from the compiled graph of the
 * current RuntimeDefinitions, instances from the container (resolved per call, as tagged services were).
 */
final readonly class PluginContributions
{
    public function __construct(private Container $container) {}

    public function graph(): CompiledPluginGraph
    {
        return $this->container->make(RuntimeDefinitions::class)->plugins;
    }

    /** @return list<MessageContributor> */
    public function messageContributors(): array
    {
        return $this->make($this->graph()->messageContributors, MessageContributor::class);
    }

    /** @return list<string> relations every message read eager-loads for the space */
    public function messageEagerLoads(Space $space): array
    {
        $relations = [];
        foreach ($this->messageContributors() as $contributor) {
            $relations = [...$relations, ...$contributor->eagerLoads($space)];
        }

        return array_values(array_unique($relations));
    }

    /** The registered provider of message files, or null when no plugin provides files. */
    public function messageFileSource(): ?MessageFileSource
    {
        $class = $this->graph()->messageFiles;

        return $class === null ? null : $this->make([$class], MessageFileSource::class)[0] ?? null;
    }

    /** The probes plugins registered, one per MediaKind. */
    public function mediaProbes(): MediaProbes
    {
        return new MediaProbes($this->container, $this->graph()->mediaProbes);
    }

    /** @return list<MessagePurgeMember> */
    public function purgeMembers(): array
    {
        return $this->make($this->graph()->purgeMembers, MessagePurgeMember::class);
    }

    /** @return list<OutboxConsumer> */
    public function outboxConsumers(): array
    {
        return $this->make($this->graph()->outboxConsumers, OutboxConsumer::class);
    }

    /** @return list<RetentionPruner> */
    public function pruners(): array
    {
        return $this->make($this->graph()->pruners, RetentionPruner::class);
    }

    /** @return list<HealthCheck> */
    public function healthChecks(): array
    {
        return $this->make($this->graph()->healthChecks, HealthCheck::class);
    }

    /** @return list<ProjectionRebuilder> */
    public function rebuilders(): array
    {
        return $this->make($this->graph()->rebuilders, ProjectionRebuilder::class);
    }

    /** @return list<string> allowed values of a telemetry label contributed by plugins */
    public function telemetryLabels(string $label): array
    {
        return $this->graph()->telemetryLabels[$label] ?? [];
    }

    /** @return array<string, array{0: string, 1: class-string}> entity key => [table suffix, base model] */
    public function spaceEntities(): array
    {
        return $this->graph()->spaceEntities;
    }

    /**
     * @template T of object
     *
     * @param  list<class-string>  $classes
     * @param  class-string<T>  $type
     * @return list<T>
     */
    private function make(array $classes, string $type): array
    {
        $instances = [];
        foreach ($classes as $class) {
            $instance = $this->container->make($class);

            if (! $instance instanceof $type) {
                throw new LogicException("Plugin contribution {$class} does not implement {$type}.");
            }
            $instances[] = $instance;
        }

        return $instances;
    }
}
