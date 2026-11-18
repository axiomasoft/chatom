<?php

declare(strict_types=1);

namespace Acme\LegacyHost;

use Chatom\Actors\Contracts\Actor;
use Chatom\Attachments\Models\Attachment;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProjectsActionState;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Internal\Compatibility\LegacyHostNodeStateAdapter;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use ReflectionClass;

final class HostPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.legacy-host');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->schema(HostSchema::class)->node(self::definition());
    }

    public static function definition(): NodeDefinition
    {
        return NodeDefinition::make('acme.counter')->storage(NodeStorage::ChildState, HostState::class, 'hoststate')
            ->reference(ReferencePolicy::Both)->interactive(HostHandler::class);
    }
}

final class HostSchema implements SchemaComponent
{
    public function id(): string
    {
        return 'hoststate';
    }

    public function tables(): array
    {
        return ['host_node_states'];
    }

    public function steps(): array
    {
        return [];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }
}

class HostState extends Model
{
    protected $guarded = [];

    protected $casts = ['data' => 'array', 'version' => 'integer'];

    public static function forSpace(SchemaSpace $space): static
    {
        $model = new static;
        $model->setConnection($space->connection);
        $model->setTable($space->table('host_node_states'));

        return $model;
    }
}

final class ExternalLookingCoreModel extends Message
{
    public function getTable(): string
    {
        return $this->table ?? parent::getTable();
    }

    public static function forSpace(SchemaSpace $space): static
    {
        $model = new self;
        $model->setConnection($space->connection);
        $model->setTable($space->table('host_node_states'));

        return $model;
    }
}

final class CoreTableState extends HostState
{
    public static function forSpace(SchemaSpace $space): static
    {
        $model = parent::forSpace($space);
        $model->setTable($space->table('messages'));

        return $model;
    }
}

final class ExternalLookingAttachment extends Attachment
{
    public function getTable(): string
    {
        return $this->table ?? parent::getTable();
    }

    public static function forSpace(SchemaSpace $space): static
    {
        $model = new self;
        $model->setConnection($space->connection);
        $model->setTable($space->table('host_node_states'));

        return $model;
    }
}

final class WrongConnectionState extends HostState
{
    public static function forSpace(SchemaSpace $space): static
    {
        $model = parent::forSpace($space);
        $model->setConnection('p25_host_other');

        return $model;
    }
}

final class HostHandler implements ExtensionHandler, ProjectsActionState
{
    public static int $mutations = 0;

    public function handle(string $actionId, mixed $value, Model $instance, Actor $actor): array
    {
        self::$mutations++;
        $instance->setAttribute('data', ['count' => ($instance->data['count'] ?? 0) + 1]);
        $instance->save();

        return $this->projectAction($instance, $actor);
    }

    public function projectAction(Model $instance, Actor $actor): array
    {
        return ['count' => $instance->data['count'] ?? 0];
    }
}

final class HostEnvironment
{
    public static function make(array $changes = [], ?NodeDefinition $definition = null): array
    {
        $base = app(RuntimeDefinitions::class);
        $graph = (new PluginGraphCompiler)->compile([...array_values($base->plugins->pluginClasses), HostPlugin::class]);
        $definition ??= $graph->nodes['acme.counter'];

        if ($changes !== [] || $definition !== $graph->nodes['acme.counter']) {
            // Deliberately forge runtime inputs for adversarial legacy-adapter tests. They do not claim cache/compile proof.
            $reflection = new ReflectionClass(CompiledPluginGraph::class);
            $forged = $reflection->newInstanceWithoutConstructor();
            foreach (array_replace(get_object_vars($graph), ['nodes' => [...$graph->nodes, 'acme.counter' => $definition]], $changes) as $property => $value) {
                $reflection->getProperty($property)->setValue($forged, $value);
            }
            $graph = $forged;
        }
        $schema = new CompiledSchema([...$base->compiledSchema->components,
            'hoststate' => ['tables' => ['host_node_states'], 'depends_on' => ['core'], 'steps' => []]],
            $base->compiledSchema->spaces,
            array_replace($base->compiledSchema->applicable, ['default' => [...$base->compiledSchema->applicable['default'], 'hoststate']]));
        $definitions = new RuntimeDefinitions(...array_replace(get_object_vars($base), ['plugins' => $graph, 'compiledSchema' => $schema]));
        $adapter = new LegacyHostNodeStateAdapter($definitions, $schema,
            app(SpaceRegistry::class), app(SpaceTransactions::class));

        return [$adapter, $definition, $definitions, $schema];
    }
}
