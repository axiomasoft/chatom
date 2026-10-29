<?php

declare(strict_types=1);

use Chatom\Agents\Data\AgentDefinition;
use Chatom\Audit\Data\AuditSinkDefinition;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventFamily;
use Chatom\Events\EventSubscription;
use Chatom\Forum\ForumPlugin;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\Data\PrunerDefinition;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\Compilation\ContributionCatalogue;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Data\RebuilderDefinition;
use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Unit\Plugins\Identity\Actions;
use Chatom\Tests\Unit\Plugins\Identity\Codec;
use Chatom\Tests\Unit\Plugins\Identity\ConsoleCommand;
use Chatom\Tests\Unit\Plugins\Identity\Entity;
use Chatom\Tests\Unit\Plugins\Identity\Handler;
use Chatom\Tests\Unit\Plugins\Identity\OtherHandler;
use Chatom\Tests\Unit\Plugins\Identity\OtherPlugin;
use Chatom\Tests\Unit\Plugins\Identity\OwnerPlugin;
use Chatom\Tests\Unit\Plugins\Identity\Ports;
use Chatom\Tests\Unit\Plugins\Identity\Provider;
use Chatom\Tests\Unit\Plugins\Identity\ReservedHandler;
use Chatom\Tests\Unit\Plugins\Identity\RuntimeStage;
use Chatom\Tests\Unit\Plugins\Identity\Schema;
use Chatom\Tests\Unit\Plugins\Identity\Section;
use Chatom\Tests\Unit\Plugins\Identity\SubscriptionHandler;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
use Illuminate\Container\Container;

require_once __DIR__.'/Support/plugins.php';
require_once __DIR__.'/Support/identities.php';

beforeEach(function (): void {
    FixturePlugin::reset();
    foreach ([Handler::class, Section::class, Schema::class, ConsoleCommand::class, Provider::class, RuntimeStage::class, Ports::class, Codec::class] as $class) {
        $class::$constructed = 0;
        $class::$forbidden = false;
    }
});

/** Every class-only identity slot has a valid handler; negatives must fail on identity, not a missing type. */
function typedIdentityCases(): array
{
    return [
        'config' => ['configDefinitions', new ConfigSectionDefinition('fixture.config', Section::class)],
        'schema' => ['schemaDefinition', new SchemaDefinition('fixture', Schema::class)],
        'commands' => ['commandDefinitions', new CommandDefinition('fixture:command', ConsoleCommand::class)],
        'spaces' => ['spaceDefinition', new SpaceDefinition('fixture', Provider::class)],
        'rebuilders' => ['rebuilderDefinition', new RebuilderDefinition('PRJ-FIXTURE', Handler::class)],
        'healthChecks' => ['healthCheckDefinition', new HealthCheckDefinition('fixture.health', Handler::class)],
        'pruners' => ['prunerDefinition', new PrunerDefinition('fixture.pruner', Handler::class)],
        'purgeMembers' => ['purgeMemberDefinition', new PurgeMemberDefinition('fixture.purge', Handler::class)],
        'outboxConsumers' => ['outboxConsumerDefinition', new OutboxConsumerDefinition('fixture.handler', Handler::class)],
        'messageContributors' => ['messageContributorDefinition', new MessageContributorDefinition('fixture.handler', Handler::class, ['fixture_field'])],
    ];
}

it('compiles every typed identity without constructor effects and roundtrips its owner key and handler', function (string $slot): void {
    [$method, $definition] = typedIdentityCases()[$slot];
    $class = $definition->handler;
    $class::$forbidden = true;
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->{$method}($definition));
    $graph = (new PluginGraphCompiler)->compile([$plugin]);
    $codec = new DefinitionsCodec;
    $cached = $codec->decode($codec->encode($graph));
    expect($cached)->toBeInstanceOf(CompiledPluginGraph::class)
        ->and($codec->encode($cached))->toBe($codec->encode($graph))
        ->and(array_values($cached->identities[$slot])[0])->toMatchArray(['owner' => 'fixture.identity', 'handler' => $class])
        ->and($class::$constructed)->toBe(0);
    $encoded = $codec->encode($graph);
    $field = match ($slot) {
        'config' => 'sections', 'schema' => 'schemaComponents', default => $slot,
    };
    $encoded['a'][$field] = ['@a' => []];
    expect(fn () => $codec->decode($encoded))->toThrow(LogicException::class, 'PLUGIN_CACHE_GRAPH_INVALID');
    ConformanceProofControl::rejections('tests/Unit/Plugins/ContributionIdentityCompilerTest.php::compiles every typed identity without constructor effects and roundtrips its owner key and handler', 'contribution-identity/v1', ['cache' => fn () => $codec->decode($encoded)], $this->dataName());

})->with(array_keys(ContributionCatalogue::DEFINITIONS));

it('rejects duplicate declarations of every typed identity even from the same owner', function (string $slot): void {
    [$method, $definition] = typedIdentityCases()[$slot];
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->{$method}($definition)->{$method}($definition));
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(function (InvalidPluginGraphException $e): void {
        expect($e->getMessage())->toContain('PLUGIN_DUPLICATE_CONTRIBUTION', '(fixture.identity, fixture.identity)', 'declarations [', '[0]', '[1]');
    });
    ConformanceProofControl::rejections('tests/Unit/Plugins/ContributionIdentityCompilerTest.php::rejects duplicate declarations of every typed identity even from the same owner', 'contribution-identity/v1', ['compile' => fn () => (new PluginGraphCompiler)->compile([$plugin])], $this->dataName());

})->with(array_keys(ContributionCatalogue::DEFINITIONS));

it('rejects distinct handler classes with one logical key for either owner order', function (bool $sameOwner, bool $reverse, string $method): void {
    $type = $method === 'healthCheckDefinition' ? HealthCheckDefinition::class : OutboxConsumerDefinition::class;
    $key = $method === 'healthCheckDefinition' ? 'fixture.health' : 'chatom.forum.flag-audit';
    $a = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r) use ($sameOwner, $method, $type, $key): void {
        $r->{$method}(new $type($key, Handler::class));

        if ($sameOwner) {
            $r->{$method}(new $type($key, OtherHandler::class));
        }
    });
    $b = OtherPlugin::define(new PluginManifest('other.identity'), $sameOwner ? null : static fn (PluginRegistrar $r) => $r->{$method}(new $type($key, OtherHandler::class)));
    expect(fn () => (new PluginGraphCompiler)->compile($reverse ? [$b, $a] : [$a, $b]))->toThrow(function (InvalidPluginGraphException $e) use ($sameOwner, $key): void {
        expect($e->getMessage())->toContain($key, Handler::class, OtherHandler::class, 'fixture.identity');

        if (! $sameOwner) {
            expect($e->getMessage())->toContain('other.identity');
        }
    });
})->with([false, true])->with([false, true])->with(['healthCheckDefinition', 'outboxConsumerDefinition']);

it('preclaims reserved core identities and message output fields', function (string $method, object $definition): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->{$method}($definition));
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(InvalidPluginGraphException::class, '(core, fixture.identity)');
})->with([
    ['healthCheckDefinition', new HealthCheckDefinition('DOC-STORED', Handler::class)],
    ['outboxConsumerDefinition', new OutboxConsumerDefinition('core.integration', Handler::class)],
    ['rebuilderDefinition', new RebuilderDefinition('PRJ-ACTIVITY', Handler::class)],
    ['schemaDefinition', new SchemaDefinition('core', Schema::class)],
    ['configDefinitions', new ConfigSectionDefinition('chatom.messages', Section::class)],
    ['messageContributorDefinition', new MessageContributorDefinition('nodes', Handler::class, [])],
    ['messageContributorDefinition', new MessageContributorDefinition('fixture.handler', Handler::class, ['nodes'])],
    ['messageContributorDefinition', new MessageContributorDefinition('fixture.handler', Handler::class, ['attachments'])],
    ['commandDefinitions', new CommandDefinition('chatom:doctor', ConsoleCommand::class)],
    ['stage', StageDefinition::make('core.parse-mentions')->for('message.send')->in(Phase::Validate)->handledBy(RuntimeStage::class)],
]);

it('rejects overlapping owned output fields even under different contributor keys', function (): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r
        ->messageContributorDefinition(new MessageContributorDefinition('fixture.one', Handler::class, ['widget']))
        ->messageContributorDefinition(new MessageContributorDefinition('fixture.two', OtherHandler::class, ['widget'])));
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(InvalidPluginGraphException::class, 'message output field widget');
});

it('validates handler type for each typed slot', function (string $slot): void {
    [$method, $definition] = typedIdentityCases()[$slot];
    $type = $definition::class;
    $property = ContributionCatalogue::DEFINITIONS[$slot][1];
    $invalid = $slot === 'messageContributors' ? new $type($definition->{$property}, Section::class, []) : new $type($definition->{$property}, $slot === 'config' ? Handler::class : Section::class);
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->{$method}($invalid));
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(InvalidPluginGraphException::class, 'PLUGIN_INVALID_CONTRIBUTION');
})->with(array_keys(ContributionCatalogue::DEFINITIONS));

it('keeps legacy identities runtime checked without constructing legacy handlers during compile', function (): void {
    Handler::$forbidden = true;
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->healthCheck(Handler::class)->healthCheck(OtherHandler::class));
    $graph = (new PluginGraphCompiler)->compile([$plugin]);
    expect($graph->identities)->toBe([])->and(Handler::$constructed)->toBe(0);
    Handler::$forbidden = false;
    $contributions = identityRuntime($graph);
    expect(fn () => $contributions->healthChecks())->toThrow(LogicException::class, 'PLUGIN_RUNTIME_IDENTITY_DUPLICATE');
});

function identityRuntime(CompiledPluginGraph $graph): PluginContributions
{
    $runtime = new ReflectionClass(RuntimeDefinitions::class);
    $definitions = $runtime->newInstanceWithoutConstructor();
    $runtime->getProperty('plugins')->setValue($definitions, $graph);
    $container = new Container;
    $container->instance($runtime->getName(), $definitions);

    return new PluginContributions($container);
}

it('checks declared and actual runtime identity including cached definitions', function (bool $cached): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->healthCheckDefinition(new HealthCheckDefinition('fixture.wrong', Handler::class)));
    $graph = (new PluginGraphCompiler)->compile([$plugin]);
    $codec = new DefinitionsCodec;

    if ($cached) {
        $graph = $codec->decode($codec->encode($graph));
    }
    expect(fn () => identityRuntime($graph)->healthChecks())->toThrow(LogicException::class, 'PLUGIN_RUNTIME_IDENTITY_MISMATCH');
})->with([false, true]);

it('rejects malformed cache identities instead of silently replacing a compiled handler', function (string $mutation): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->healthCheckDefinition(new HealthCheckDefinition('fixture.health', Handler::class)));
    $codec = new DefinitionsCodec;
    $encoded = $codec->encode((new PluginGraphCompiler)->compile([$plugin]));
    match ($mutation) {
        'owner' => $encoded['a']['identities']['@a']['healthChecks']['@a']['fixture.health']['@a']['owner'] = 'absent.owner',
        'handler' => $encoded['a']['identities']['@a']['healthChecks']['@a']['fixture.health']['@a']['handler'] = Section::class,
        'slot' => $encoded['a']['identities']['@a']['unknownRequired'] = ['@a' => []],
    };
    expect(fn () => $codec->decode($encoded))->toThrow(LogicException::class, 'PLUGIN_CACHE_GRAPH_INVALID');
    ConformanceProofControl::rejections('tests/Unit/Plugins/ContributionIdentityCompilerTest.php::rejects malformed cache identities instead of silently replacing a compiled handler', 'contribution-identity/v1', ['cache' => fn () => $codec->decode($encoded)], $this->dataName());

})->with(['owner', 'handler', 'slot']);

function otherIdentityCases(): array
{
    $ports = Ports::class;
    $stage = RuntimeStage::class;

    return [
        'stages' => static fn (PluginRegistrar $r) => $r->stage(StageDefinition::make('fixture.validate')->for('message.send')->in(Phase::Validate)->handledBy($stage)),
        'operations' => static fn (PluginRegistrar $r) => identityOperation($r),
        'channelTypes' => static fn (PluginRegistrar $r) => $r->channelType('fixture', new ChannelTypeDefinition),
        'channelActions' => static fn (PluginRegistrar $r) => $r->channelActions(Actions::class),
        'capabilities' => static fn (PluginRegistrar $r) => $r->capability(new CapabilityDefinition('fixture_feature')),
        'drivers' => static fn (PluginRegistrar $r) => $r->driver(DriverKind::Storage, 'fixture', $ports),
        'routes' => static fn (PluginRegistrar $r) => $r->routes(__FILE__),
        'messageFiles' => static fn (PluginRegistrar $r) => $r->messageFiles($ports),
        'mediaProbes' => static fn (PluginRegistrar $r) => $r->mediaProbe(MediaKind::Voice, $ports),
        'spaceEntities' => static fn (PluginRegistrar $r) => $r->spaceEntity('fixture', 'Fixture', Entity::class),
        'models' => static fn (PluginRegistrar $r) => $r->model('fixture', Entity::class),
        'agents' => static fn (PluginRegistrar $r) => $r->agent(new AgentDefinition('fixture', $ports, $ports, durable: true, handlerKey: 'fixture.agent')),
        'nodes' => static fn (PluginRegistrar $r) => $r->node(NodeDefinition::make('fixture.node')->codec(Codec::class)),
        'deliveries' => static fn (PluginRegistrar $r) => $r->delivery(new DeliveryDefinition('fixture.identity.delivery', $ports, 1, [1])),
        'searchProjections' => static fn (PluginRegistrar $r) => $r->searchProjection(new SearchProjectionDefinition('fixture.search', $ports, 1)),
        'auditSinks' => static fn (PluginRegistrar $r) => $r->auditSink(new AuditSinkDefinition('fixture.audit', $ports, 1)),
        'eventFamilies' => static fn (PluginRegistrar $r) => $r->eventFamily(new EventFamily('fixture.fact', 'fixture.identity.fact', EventKind::DomainFact, EventAudience::Shared, 'fixture.identity.fact', 'fixture', 'none', owner: 'fixture.identity')),
        'eventSubscriptions' => static fn (PluginRegistrar $r) => $r->eventSubscription(new EventSubscription('fixture.identity.subscription', ['chatom.forum.topic.created'], SubscriptionHandler::class, EventRecipientPolicy::Channel)),
        'telemetryLabels' => static fn (PluginRegistrar $r) => $r->telemetryLabels('fixture_label', 'example'),
    ];
}

function identityOperation(PluginRegistrar $r): void
{
    \Chatom\Tests\Unit\Plugins\Identity\registerOperation($r);
}

it('accepts a legal declaration and rejects a duplicate for every remaining catalogue slot', function (string $slot): void {
    $register = otherIdentityCases()[$slot];
    $manifest = new PluginManifest('fixture.identity', resourceRoot: dirname(__DIR__, 2).'/Fixtures/Plugins/Identity/resources');
    $plugin = OwnerPlugin::define($manifest, $register);
    $plugins = $slot === 'eventSubscriptions' ? [$plugin, ForumPlugin::class] : [$plugin];
    $graph = (new PluginGraphCompiler)->compile($plugins);
    expect($graph->order)->toContain('fixture.identity');
    $codec = new DefinitionsCodec;
    $encoded = $codec->encode($graph);
    $encoded['a'][$slot] = $slot === 'messageFiles' ? null : ['@a' => []];
    expect(fn () => $codec->decode($encoded))->toThrow(LogicException::class, 'PLUGIN_CACHE_GRAPH_INVALID');
    OwnerPlugin::define($manifest, static function (PluginRegistrar $r) use ($register): void {
        $register($r);
        $register($r);
    });
    expect(fn () => (new PluginGraphCompiler)->compile($plugins))->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION');
    ConformanceProofControl::rejections('tests/Unit/Plugins/ContributionIdentityCompilerTest.php::accepts a legal declaration and rejects a duplicate for every remaining catalogue slot', 'contribution-identity/v1', ['cache' => fn () => $codec->decode($encoded), 'duplicate' => fn () => (new PluginGraphCompiler)->compile($plugins)], $this->dataName());

})->with(['stages', 'operations', 'channelTypes', 'channelActions', 'capabilities', 'drivers', 'routes', 'messageFiles', 'mediaProbes', 'spaceEntities', 'models', 'agents', 'nodes', 'deliveries', 'searchProjections', 'auditSinks', 'eventFamilies', 'eventSubscriptions', 'telemetryLabels']);

it('rejects an unknown required slot rather than discarding its declaration', function (): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r): void {
        (new ReflectionProperty($r, 'declarations'))->setValue($r, ['unknownRequired' => ['fixture']]);
    });
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(InvalidPluginGraphException::class, 'PLUGIN_UNKNOWN_REQUIRED_SLOT');
});

it('composes the existing pipeline compiler for unknown capabilities missing anchors and cycles', function (string $case): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r) use ($case): void {
        $stage = StageDefinition::make('fixture.validate')->for('message.send')->in(Phase::Validate)->handledBy(RuntimeStage::class);
        $r->stage(match ($case) {
            'capability' => $stage->requires('unknown_required'), 'anchor' => $stage->after('fixture.absent'), 'cycle' => $stage->before('fixture.other'),
        });

        if ($case === 'cycle') {
            $r->stage(StageDefinition::make('fixture.other')->for('message.send')->in(Phase::Validate)->before('fixture.validate')->handledBy(RuntimeStage::class));
        }
    });
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(InvalidPluginGraphException::class, match ($case) {
        'capability' => 'unknown capability', 'anchor' => 'does not exist', 'cycle' => 'cycle',
    });
    ConformanceProofControl::rejections('tests/Unit/Plugins/ContributionIdentityCompilerTest.php::composes the existing pipeline compiler for unknown capabilities missing anchors and cycles', 'contribution-identity/v1', ['compile' => fn () => (new PluginGraphCompiler)->compile([$plugin])], $this->dataName());

})->with(['capability', 'anchor', 'cycle']);

it('canonicalizes shuffled declarations as well as shuffled plugin registration', function (): void {
    $definitions = [
        static fn (PluginRegistrar $r) => $r->healthCheckDefinition(new HealthCheckDefinition('fixture.health', Handler::class)),
        static fn (PluginRegistrar $r) => $r->prunerDefinition(new PrunerDefinition('fixture.prune', Handler::class)),
        static fn (PluginRegistrar $r) => $r->telemetryLabels('fixture_kind', 'second'),
        static fn (PluginRegistrar $r) => $r->telemetryLabels('fixture_kind', 'first'),
    ];
    $encoded = null;
    foreach ([$definitions, array_reverse($definitions), [$definitions[2], $definitions[0], $definitions[3], $definitions[1]]] as $shuffled) {
        $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r) use ($shuffled): void {
            foreach ($shuffled as $register) {
                $register($r);
            }
        });
        $codec = new DefinitionsCodec;
        $candidate = $codec->encode((new PluginGraphCompiler)->compile([$plugin]));
        $encoded ??= $candidate;
        expect($candidate)->toBe($encoded)->and($codec->encode($codec->decode($candidate)))->toBe($encoded);
    }
    $candidate['a']['order']['@a'][] = 'fixture.identity';
    expect(fn () => $codec->decode($candidate))->toThrow(LogicException::class, 'PLUGIN_CACHE_GRAPH_INVALID');
    ConformanceProofControl::rejections('tests/Unit/Plugins/ContributionIdentityCompilerTest.php::canonicalizes shuffled declarations as well as shuffled plugin registration', 'contribution-identity/v1', ['duplicate_owner_order' => fn () => $codec->decode($candidate)]);

});

it('refuses a delivery consumer used as an in-transaction stage instead of the Stage contract', function (): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r): void {
        $r->stage(StageDefinition::make('fixture.wrong-mechanism')->for('message.send')->in(Phase::Project)->handledBy(Handler::class));
    });
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(InvalidPluginGraphException::class, 'Stage');
    ConformanceProofControl::rejections('tests/Unit/Plugins/ContributionIdentityCompilerTest.php::refuses a delivery consumer used as an in-transaction stage instead of the Stage contract', 'contribution-identity/v1', ['compile' => fn () => (new PluginGraphCompiler)->compile([$plugin])]);

});

it('rejects a cached graph that reintroduces an explicitly disabled owner', function (): void {
    $proofObservations = [];
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->healthCheckDefinition(new HealthCheckDefinition('fixture.health', Handler::class)));
    $codec = new DefinitionsCodec;
    $encoded = $codec->encode((new PluginGraphCompiler)->compile([$plugin]));
    $encoded['a']['disabled'] = ['@a' => ['fixture.identity']];
    expect(ConformanceProofControl::observeException(fn () => $codec->decode($encoded), $proofObservations, 'attempt-1'))->toThrow(LogicException::class, 'PLUGIN_CACHE_GRAPH_INVALID');
    ConformanceProofControl::verifyExceptions('tests/Unit/Plugins/ContributionIdentityCompilerTest.php::rejects a cached graph that reintroduces an explicitly disabled owner', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('defers legacy reserved identity checks until runtime without granting a compiled identity', function (string $method, string $accessor): void {
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static fn (PluginRegistrar $r) => $r->{$method}(ReservedHandler::class));
    $graph = (new PluginGraphCompiler)->compile([$plugin]);
    expect($graph->identities)->toBe([]);
    expect(fn () => identityRuntime($graph)->{$accessor}())->toThrow(LogicException::class, $method === 'healthCheck' ? 'PLUGIN_RUNTIME_IDENTITY_DUPLICATE' : 'OUTBOX_CONSUMER_KEY_DUPLICATE');
})->with([['healthCheck', 'healthChecks'], ['outboxConsumer', 'outboxConsumers']]);

it('rejects the same handler through typed and legacy adapters in either order', function (bool $reverse): void {
    $typed = static fn (PluginRegistrar $r) => $r->healthCheckDefinition(new HealthCheckDefinition('fixture.health', Handler::class));
    $legacy = static fn (PluginRegistrar $r) => $r->healthCheck(Handler::class);
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r) use ($typed, $legacy, $reverse): void {
        foreach ($reverse ? [$typed, $legacy] : [$legacy, $typed] as $register) {
            $register($r);
        }
    });
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))->toThrow(InvalidPluginGraphException::class, 'healthChecks handler');
})->with([false, true]);
