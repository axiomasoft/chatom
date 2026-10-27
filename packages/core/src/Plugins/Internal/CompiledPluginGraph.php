<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Agents\Data\AgentDefinition;
use Chatom\Audit\Data\AuditSinkDefinition;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\EventFamily;
use Chatom\Events\EventSubscription;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Contracts\MessageFileSource;
use Illuminate\Database\Eloquent\Model;

/**
 * The compiled plugin graph: the merged contributions of the enabled plugins in topological order (ties by id).
 * A promoted field of RuntimeDefinitions, so it is read from the chatom:optimize cache without instantiating a plugin.
 * Every field is a list of class names, scalars or readonly value objects (DefinitionsCodec round trip).
 */
final readonly class CompiledPluginGraph implements GraphView
{
    /**
     * @param  array<string, AgentDefinition>  $agents  actor type => definition
     * @param  string  $key  fingerprint of the compiler inputs (registered classes, disabled ids)
     * @param  list<string>  $order  enabled plugin ids, by id
     * @param  array<string, ?string>  $resourceRoots  enabled plugin id => absolute resource root (null = no resources)
     * @param  array<string, list<string>>  $databases  enabled plugin id => supported database drivers (empty = all)
     * @param  list<string>  $disabled
     * @param  list<class-string<ConfigSection>>  $sections
     * @param  list<class-string<SchemaComponent>>  $schemaComponents  core and audit components first
     * @param  list<StageDefinition>  $stages
     * @param  array<string, string>  $stageOwners  stage id => plugin id
     * @param  list<OperationDefinition>  $operations
     * @param  array<string, string>  $operationOwners  operation id => plugin id
     * @param  array<string, ChannelTypeDefinition>  $channelTypes
     * @param  array<string, string>  $channelActions  grant key => plugin id, for the actions plugins add to core's ChannelAction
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
     * @param  class-string<MessageFileSource>|null  $messageFiles  the one provider of message files
     * @param  array<string, class-string<MediaProbe>>  $mediaProbes  MediaKind value => the one probe of the kind
     * @param  array<string, array{0: string, 1: class-string<Model>}>  $spaceEntities  key => [table suffix, model] (chatom:make-space)
     * @param  array<string, class-string<Model>>  $models  default `chatom.models` of plugin space entities (host config wins)
     * @param  list<EventFamily>  $eventFamilies
     * @param  array<string, list<string>>  $telemetryLabels
     * @param  array<string, NodeDefinition>  $nodes  slug => definition, core nodes first
     * @param  array<string, string>  $nodeOwners  slug => plugin id ('core' for built-in nodes)
     * @param  array<class-string, string>  $schemaOwners  schema component class => plugin id of the enabled plugins
     * @param  array<string, class-string>  $pluginClasses  compiled plugin owner => declaring class
     * @param  array<string, DeliveryDefinition>  $deliveries  consumer key => declaration
     * @param  array<string, string>  $deliveryOwners  consumer key => declaring plugin ID
     */
    public function __construct(
        public string $key = '',
        public array $order = [],
        public array $resourceRoots = [],
        public array $databases = [],
        public array $disabled = [],
        public array $sections = [],
        public array $schemaComponents = [],
        public array $stages = [],
        public array $stageOwners = [],
        public array $operations = [],
        public array $operationOwners = [],
        public array $channelTypes = [],
        public array $channelActions = [],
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
        public array $nodeOwners = [],
        public array $schemaOwners = [],
        public array $agents = [],
        public ?string $messageFiles = null,
        public array $mediaProbes = [],
        public array $pluginClasses = [],
        public array $deliveries = [],
        public array $deliveryOwners = [],
        /** @var array<string, string> family key => immutable JSON schema */
        public array $eventSchemas = [],
        /** @var array<string, EventSubscription> */
        public array $eventSubscriptions = [],
        /** @var array<string, SearchProjectionDefinition> */
        public array $searchProjections = [],
        /** @var array<string, AuditSinkDefinition> */
        public array $auditSinks = [],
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

    /** Absolute `resources` directory of an enabled plugin, or null when it ships none. */
    public function resourceRoot(string $owner): ?string
    {
        return $this->resourceRoots[$owner] ?? null;
    }

    /** @return class-string|null */
    public function driver(string $type, string $name): ?string
    {
        return $this->drivers[$type][$name] ?? null;
    }
}
