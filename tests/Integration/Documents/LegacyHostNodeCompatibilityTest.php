<?php

declare(strict_types=1);

use Acme\LegacyHost\CoreTableState;
use Acme\LegacyHost\ExternalLookingAttachment;
use Acme\LegacyHost\ExternalLookingCoreModel;
use Acme\LegacyHost\HostEnvironment;
use Acme\LegacyHost\HostHandler;
use Acme\LegacyHost\HostPlugin;
use Acme\LegacyHost\HostSchema;
use Acme\LegacyHost\HostState;
use Acme\LegacyHost\WrongConnectionState;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Documents\Internal\Compatibility\LegacyHostExtensionAdapter;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\Pipeline\ResolvedNode;
use Chatom\Documents\NodeDefinition;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Support\Composition\PollStateFixture as Poll;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../../Fixtures/Documents/LegacyHostFixture.php';
uses(DatabaseMigrations::class);

final class ObservedLegacyHostState extends HostState
{
    protected $guarded = ['version', 'source_type', 'source_id'];

    public static array $metadataWrites = [];

    public function forceFill(array $attributes): static
    {
        self::$metadataWrites[] = 'forceFill';

        return parent::forceFill($attributes);
    }

    public function fill(array $attributes): static
    {
        if (array_key_exists('source_type', $attributes)) {
            self::$metadataWrites[] = ['fill', self::isUnguarded()];
        }

        return parent::fill($attributes);
    }
}

/** A real compiled external descriptor paired with a disposable owned physical table. */
function legacyHostAdapter(array $graphChanges = [], ?NodeDefinition $definition = null): array
{
    return HostEnvironment::make($graphChanges, $definition);
}

beforeEach(function (): void {
    Schema::create('chatom_host_node_states', function (Blueprint $table): void {
        $table->increments('id');
        $table->string('message_id');
        $table->string('instance_id');
        $table->integer('version');
        $table->json('data');
        $table->string('source_type')->nullable();
        $table->string('source_id')->nullable();
        $table->timestamps();
        $table->unique(['message_id', 'instance_id']);
    });
    HostHandler::$mutations = 0;
});

it('preserves external metadata fill hooks and restores the mass-assignment guard', function (): void {
    $definition = new NodeDefinition(...array_replace(get_object_vars(HostPlugin::definition()), ['stateModel' => ObservedLegacyHostState::class]));
    [$adapter, $definition] = legacyHostAdapter(definition: $definition);
    $space = SpaceId::from('default');
    $model = $adapter->guard($definition, $space, 'LEGACY_HOST_NODE_REQUIRED');
    $model->forceFill([
        'message_id' => 'host-message', 'instance_id' => 'counter', 'version' => 1,
        'source_type' => 'host.counter', 'source_id' => '1', 'data' => ['count' => 9],
    ])->save();
    ObservedLegacyHostState::$metadataWrites = [];

    $adapter->persist($definition, $space, 'host-message', [
        'instanceId' => 'counter', 'version' => 2, 'source' => ['type' => 'host.counter', 'id' => 2],
    ]);

    $stored = $adapter->find($definition, $space, 'host-message', 'counter');
    expect($stored->version)->toBe(2)->and($stored->source_id)->toBe('2')
        ->and($stored->data)->toBe(['count' => 9])
        ->and(ObservedLegacyHostState::$metadataWrites)->toBe(['forceFill', ['fill', true]])
        ->and(ObservedLegacyHostState::isUnguarded())->toBeFalse();
});

it('retains external-host own-schema writes reads reconciliation source health and readonly action replay', function (): void {
    [$adapter, $definition] = legacyHostAdapter();
    $space = SpaceId::from('default');
    $message = PortRows::message(PortRows::channel());
    $id = (string) $message->getKey();
    $attrs = ['instanceId' => 'counter', 'data' => ['count' => 3], 'source' => ['type' => 'host.counter', 'id' => 7]];
    $adapter->persist($definition, $space, $id, $attrs);
    $row = $adapter->find($definition, $space, $id, 'counter');
    $proofObservations = ['persisted' => ['data' => $row->data, 'source_id' => $row->source_id]];
    expect($row->data)->toBe(['count' => 3])->and($row->source_id)->toBe('7');
    $row->forceFill(['data' => ['count' => 9], 'source_type' => 'App\\LegacyCounter'])->save();
    $attrs['source']['type'] = 'App\\LegacyCounter';
    $adapter->persist($definition, $space, $id, $attrs);
    $proofObservations['legacy_read'] = ['data' => $adapter->loadRows($definition, $space, [$id])[0]->data, 'health' => $adapter->inspectStored($definition, $space)];
    expect($adapter->loadRows($definition, $space, [$id])[0]->data)->toBe(['count' => 9])
        ->and($adapter->inspectStored($definition, $space))->toBe(['legacy_source_types' => 1, 'status' => 'legacy']);
    $actor = app(ActorDirectory::class)->resolve(PortRows::viewer());
    $handler = new HostHandler;
    $node = new ResolvedNode($message, $definition, $row, $handler, 1);
    $bridge = new LegacyHostExtensionAdapter($adapter);
    $result = $bridge->handle($node, new NodeActionInput($id, $message->channel_id, 'default', 'counter', 'increment', null, $actor, 'host'));
    $proofObservations['action'] = ['response_state' => $result->responseState];
    expect($result->responseState)->toBe(['count' => 10]);
    $replay = $bridge->replayProjection($definition, $space, $handler, $message, $row, $actor);
    $proofObservations['replay'] = ['response_state' => $replay->responseState, 'handler_mutations' => HostHandler::$mutations];
    expect($replay->responseState)->toBe(['count' => 10])->and(HostHandler::$mutations)->toBe(1);
    $attrs['source']['type'] = 'host.counter';
    $adapter->persist($definition, $space, 'other', $attrs);
    $adapter->reconcile($definition, $space, $id, []);
    $proofObservations['reconcile'] = ['reconciled_row' => $adapter->find($definition, $space, $id, 'counter')?->getKey(), 'other_rows' => count($adapter->loadRows($definition, $space, ['other']))];
    expect($adapter->find($definition, $space, $id, 'counter'))->toBeNull()
        ->and($adapter->loadRows($definition, $space, ['other']))->toHaveCount(1);
    ConformanceProofControl::verify('tests/Integration/Documents/LegacyHostNodeCompatibilityTest.php::retains external-host own-schema writes reads reconciliation source health and readonly action replay', 'legacy-host-node/v1', [
        ...$proofObservations, 'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('rejects firstparty owners forged core models foreign components and wrong spaces before owner SQL', function (string $case): void {
    $definition = HostPlugin::definition();
    $changes = match ($case) {
        'firstparty' => ['nodeOwners' => ['acme.counter' => 'chatom.poll'], 'schemaOwners' => [HostSchema::class => 'chatom.poll']],
        'foreign-component' => ['schemaOwners' => [HostSchema::class => 'acme.other']],
        'missing-owner-metadata' => ['pluginClasses' => []],
        default => [],
    };

    if ($case === 'core-model') {
        $definition = new NodeDefinition(...array_replace(get_object_vars($definition), ['stateModel' => ExternalLookingCoreModel::class]));
    }

    if ($case === 'core-table') {
        $definition = new NodeDefinition(...array_replace(get_object_vars($definition), ['stateModel' => CoreTableState::class]));
    }

    if ($case === 'foreign-entity') {
        $definition = new NodeDefinition(...array_replace(get_object_vars($definition), ['stateModel' => ExternalLookingAttachment::class]));
    }

    if ($case === 'wrong-connection') {
        config(['database.connections.p25_host_other' => DB::connection()->getConfig()]);
        $definition = new NodeDefinition(...array_replace(get_object_vars($definition), ['stateModel' => WrongConnectionState::class]));
    }
    [$adapter, $definition] = legacyHostAdapter($changes, $definition);
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(fn () => $adapter->loadRows($definition, SpaceId::from($case === 'wrong-space' ? 'forum' : 'default'), ['test']))->toThrow(LogicException::class, 'LEGACY_HOST_NODE_REQUIRED');
    expect(DB::getQueryLog())->toBe([]);
})->with(['firstparty', 'core-model', 'core-table', 'foreign-entity', 'foreign-component', 'wrong-space', 'wrong-connection', 'missing-owner-metadata']);

it('keeps the real Poll path outside legacy host adapters', function (): void {
    app()->bind(LegacyHostNodeStateAdapter::class, static fn () => throw new LogicException('The owner path must not instantiate the legacy bridge.'));
    $message = Poll::message();
    Poll::act($message, ['A'], 'poll');
    expect(DB::table('chatom_polls')->where('message_id', $message->id->value)->count())->toBe(1)
        ->and(DB::table('chatom_host_node_states')->count())->toBe(0);
});
