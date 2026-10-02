<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\EventFamily;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\ChatSpaceProvider;

/**
 * The compiled plugin graph: the merged contributions of the enabled plugins in topological order (ties by id).
 * A promoted field of RuntimeDefinitions, so it is read from the chatom:optimize cache without instantiating a plugin.
 * Every field is a list of class names, scalars or readonly value objects (DefinitionsCodec round trip).
 */
final readonly class CompiledPluginGraph
{
    /**
     * @param  string  $key  fingerprint of the compiler inputs (registered classes, legacy declarations, disabled ids)
     * @param  list<string>  $order  enabled plugin ids, dependencies first
     * @param  array<string, string>  $packages  enabled plugin id => Composer package
     * @param  array<string, list<string>>  $databases  enabled plugin id => supported database drivers (empty = all)
     * @param  list<string>  $disabled
     * @param  list<class-string>  $sections
     * @param  list<class-string>  $schemaComponents  core and audit components first
     * @param  list<StageDefinition>  $stages
     * @param  array<string, string>  $stageOwners  stage id => plugin id
     * @param  list<OperationDefinition>  $operations
     * @param  array<string, string>  $operationOwners  operation id => plugin id
     * @param  array<string, ChannelTypeDefinition>  $channelTypes
     * @param  list<class-string<ChatSpaceProvider>>  $spaces
     * @param  list<CapabilityDefinition>  $capabilities
     * @param  array<string, array<string, class-string>>  $drivers  type => name => DriverFactory
     * @param  array<string, string>  $driverDefaults  type => name
     * @param  list<string>  $routes
     * @param  list<class-string>  $commands
     * @param  list<class-string>  $rebuilders
     * @param  list<class-string>  $healthChecks
     * @param  list<class-string>  $pruners
     * @param  list<class-string>  $purgeMembers
     * @param  list<class-string>  $outboxConsumers
     * @param  list<class-string>  $messageContributors
     * @param  array<string, array{0: string, 1: class-string}>  $spaceEntities  key => [table suffix, model] (chatom:make-space)
     * @param  array<string, class-string>  $models  default `chatom.models` of plugin space entities (host config wins)
     * @param  list<EventFamily>  $eventFamilies
     * @param  array<string, list<string>>  $telemetryLabels
     * @param  array<string, NodeDefinition>  $nodes  slug => definition, core nodes first
     * @param  array<string, string>  $nodeOwners  slug => plugin id ('core' for built-in nodes)
     * @param  array<class-string, string>  $schemaOwners  schema component class => plugin id of the enabled plugins
     * @param  array<string, class-string<MessageNodePayload>>  $nodePayloads  payload classes of LegacyBridge nodes (removed with the bridge in PLAN3.P08.5)
     */
    public function __construct(
        public string $key = '',
        public array $order = [],
        public array $packages = [],
        public array $databases = [],
        public array $disabled = [],
        public array $sections = [],
        public array $schemaComponents = [],
        public array $stages = [],
        public array $stageOwners = [],
        public array $operations = [],
        public array $operationOwners = [],
        public array $channelTypes = [],
        public array $spaces = [],
        public array $capabilities = [],
        public array $drivers = [],
        public array $driverDefaults = [],
        public array $routes = [],
        public array $commands = [],
        public array $rebuilders = [],
        public array $healthChecks = [],
        public array $pruners = [],
        public array $purgeMembers = [],
        public array $outboxConsumers = [],
        public array $messageContributors = [],
        public array $spaceEntities = [],
        public array $models = [],
        public array $eventFamilies = [],
        public array $telemetryLabels = [],
        public array $nodes = [],
        public array $nodePayloads = [],
        public array $nodeOwners = [],
        public array $schemaOwners = [],
    ) {}

    /** @return list<string> capability ids contributed by the enabled plugins */
    public function capabilityIds(): array
    {
        return array_map(static fn (CapabilityDefinition $capability): string => $capability->id, $this->capabilities);
    }

    public function capability(string $id): ?CapabilityDefinition
    {
        foreach ($this->capabilities as $capability) {
            if ($capability->id === $id) {
                return $capability;
            }
        }

        return null;
    }

    /** @return class-string|null */
    public function driver(string $type, string $name): ?string
    {
        return $this->drivers[$type][$name] ?? null;
    }
}
