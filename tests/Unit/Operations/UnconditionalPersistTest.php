<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Operations\Data\ReceiptReplay;
use Chatom\Operations\Data\ReceiptResource;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Internal\Pipeline\CompiledPipelines;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationObserver;
use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Operations\NormalizedHandleCommand;
use Chatom\Tests\Unit\Operations\Pipeline\Support\FakeDb;
use Chatom\Tests\Unit\Plugins\Identity\Handler;
use Chatom\Tests\Unit\Plugins\Identity\OwnerPlugin;
use Chatom\Tests\Unit\Plugins\Identity\RuntimeStage;
use Chatom\Tests\Unit\Plugins\Identity\WriteCommand;

require_once dirname(__DIR__).'/Plugins/Support/plugins.php';
require_once dirname(__DIR__).'/Plugins/Support/identities.php';
require_once __DIR__.'/Pipeline/Support/fixtures.php';
require_once dirname(__DIR__, 3).'/scripts/architecture-conformance.php';
require_once dirname(__DIR__, 2).'/Arch/Support/ConformanceProofControl.php';

it('executes the sole writer after typed graph composition and cache roundtrip for nonmatching filters', function (): void {
    $proof = 'tests/Unit/Operations/UnconditionalPersistTest.php::executes the sole writer after typed graph composition and cache roundtrip for nonmatching filters';
    $observations = [];
    foreach (ConformanceProofControl::control($proof)['input']['modes'] as $mode => $cached) {
        $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r): void {
            \Chatom\Tests\Unit\Plugins\Identity\registerOperation($r);
            $r->healthCheckDefinition(new HealthCheckDefinition('fixture.health', Handler::class));
        });
        $graph = (new PluginGraphCompiler)->compile([$plugin]);
        $codec = new DefinitionsCodec;

        if ($cached) {
            $graph = $codec->decode($codec->encode($graph));
        }
        $pipelines = (new PipelineCompiler)->compile([OperationChain::forPlugin('identity.write', 'fixture.identity', null)], $graph->stages, [], stageOwners: $graph->stageOwners);
        $resolver = new class implements StageResolver
        {
            public function make(string $class): object
            {
                return $class === RuntimeStage::class ? new $class : new class implements Stage
                {
                    public function handle(OperationContext $context): void {}
                };
            }
        };
        $observer = new class implements OperationObserver
        {
            public function completed(OperationContext $context): void {}

            public function afterCommitFailed(OperationContext $context, string $stage, Throwable $exception): void
            {
                throw $exception;
            }
        };
        $runner = new OperationRunner($pipelines, $resolver, new FakeDb, null, $observer, new RejectionReasons([]), static fn (Closure $work): mixed => $work());
        RuntimeStage::$forbidden = false;
        RuntimeStage::$phases = [];
        \Chatom\Tests\Unit\Operations\Pipeline\Support\trace(fn () => $runner->run(new OperationStart('identity.write', 'typed-composition', SpaceId::from('different-space'), 'main', ActorRef::of('user', 'reader'), ActorKind::Human, new WriteCommand, channelType: 'different-channel', capabilities: [])));
        $observations[$mode] = array_map(static fn (Phase $phase): string => $phase->value, RuntimeStage::$phases);
    }
    ConformanceProofControl::verify($proof, 'unconditional-persist/v1', [...$observations, 'outcome' => 'accepted', 'diagnostic' => '']);
});

/** A pure compiler probe must never construct or run a handler. */
final class UnconditionalPersistProbe implements Stage
{
    public function __construct()
    {
        throw new LogicException('The compiler constructed a runtime handler.');
    }

    public function handle(OperationContext $context): void
    {
        throw new LogicException('The compiler ran a runtime handler.');
    }
}

/** @return list<StageDefinition> */
function unconditionalPersistStages(bool $plugin): array
{
    $prefix = $plugin ? 'probe' : 'core';

    return [
        StageDefinition::make($prefix.'.authorize')->for('probe.write')->in(Phase::Authorize)->handledBy(UnconditionalPersistProbe::class),
        StageDefinition::make($prefix.'.reauthorize')->for('probe.write')->in(Phase::Reauthorize)->handledBy(UnconditionalPersistProbe::class),
        StageDefinition::make($prefix.'.persist')->for('probe.write')->in(Phase::Persist)->effects(Effects::Db)->handledBy(UnconditionalPersistProbe::class),
    ];
}

it('normalizes in Prepare and Validate while retaining identity and exact-class write-once facts', function (): void {
    $command = new NormalizedHandleCommand(' raw ');
    $context = new RunningOperation(new OperationStart(
        'probe.write', 'normalization', SpaceId::from('default'), 'main', ActorRef::of('user', 'reader'), ActorKind::Human, $command,
    ));
    foreach ([Phase::Prepare, Phase::Validate] as $phase) {
        $context->enter($phase, 'core.normalize');
        $context->replaceCommand(new NormalizedHandleCommand(trim($context->command()->body)));
        $context->assertIdentityIntact();
    }
    $first = new ReceiptResource('message', 'one');
    $context->put($first);
    $second = new ReceiptReplay(ReceiptCode::Replayed, 'message', 'one');
    $context->put($second);
    ConformanceProofControl::verify('tests/Unit/Operations/UnconditionalPersistTest.php::normalizes in Prepare and Validate while retaining identity and exact-class write-once facts',
        'unconditional-persist/v1', ['body' => $context->command()->body,
            'resource_identity' => $context->get($first::class) === $first, 'replay_identity' => $context->get($second::class) === $second,
            'outcome' => 'accepted', 'diagnostic' => '']);
});

/**
 * @param  list<StageDefinition>  $stages
 * @param  array<string, string>  $owners
 */
function compileUnconditionalPersist(array $stages, bool $plugin, array $owners = []): CompiledPipelines
{
    $operation = $plugin ? OperationChain::forPlugin('probe.write', 'test.owner', null) : new OperationChain('probe.write', $stages);

    return (new PipelineCompiler)->compile(
        [$operation],
        $plugin ? $stages : [],
        ['probe-capability'],
        stageOwners: array_replace(array_fill_keys(array_map(static fn (StageDefinition $stage): string => $stage->id, $stages), 'test.owner'), $owners),
    );
}

it('preserves unconditional owner Authorize Reauthorize and sole Persist without constructing handlers', function (): void {
    $proof = 'tests/Unit/Operations/UnconditionalPersistTest.php::preserves unconditional owner Authorize Reauthorize and sole Persist without constructing handlers';
    $observations = [];
    foreach (ConformanceProofControl::control($proof)['input']['modes'] as $mode => $plugin) {
        $pipeline = compileUnconditionalPersist(unconditionalPersistStages($plugin), $plugin)->get('probe.write');
        $persist = $pipeline->phase(Phase::Persist);
        $observations[$mode] = ['authorize' => $pipeline->phase(Phase::Authorize)[0]->id,
            'reauthorize' => $pipeline->phase(Phase::Reauthorize)[0]->id, 'writers' => count($persist),
            'persist' => $persist[0]->id, 'requires' => $persist[0]->requires,
            'spaces' => $persist[0]->spaces, 'channel_types' => $persist[0]->channelTypes];
    }
    ConformanceProofControl::verify($proof, 'unconditional-persist/v1', [...$observations, 'outcome' => 'accepted', 'diagnostic' => '']);
});

it('rejects every conditional sole Persist even with a known capability', function (): void {
    $proof = 'tests/Unit/Operations/UnconditionalPersistTest.php::rejects every conditional sole Persist even with a known capability';
    $input = ConformanceProofControl::control($proof)['input'];
    $attempts = [];
    foreach ($input['modes'] as $mode => $plugin) {
        foreach ($input['filters'] as $filter) {
            $attempts[$mode.'/'.$filter] = static function () use ($plugin, $filter): void {
                $stages = unconditionalPersistStages($plugin);
                $stages[2] = match ($filter) {
                    'requires' => $stages[2]->requires('probe-capability'),
                    'spaces' => $stages[2]->onlyFor(space: 'site-a'),
                    'channelTypes' => $stages[2]->onlyFor(channelType: 'forum_topic'),
                };
                compileUnconditionalPersist($stages, $plugin);
            };
        }
    }
    ConformanceProofControl::rejections($proof, 'unconditional-persist/v1', $attempts);
});

it('rejects zero or two owner writers', function (): void {
    $proof = 'tests/Unit/Operations/UnconditionalPersistTest.php::rejects zero or two owner writers';
    $input = ConformanceProofControl::control($proof)['input'];
    $attempts = [];
    foreach ($input['modes'] as $mode => $plugin) {
        foreach ($input['counts'] as $count) {
            $attempts[$mode.'/'.$count] = static function () use ($plugin, $count): void {
                $stages = unconditionalPersistStages($plugin);

                if ($count === 0) {
                    array_pop($stages);
                } else {
                    $stages[] = StageDefinition::make(($plugin ? 'probe' : 'core').'.second-persist')->for('probe.write')
                        ->in(Phase::Persist)->effects(Effects::Db)->handledBy(UnconditionalPersistProbe::class);
                }
                compileUnconditionalPersist($stages, $plugin);
            };
        }
    }
    ConformanceProofControl::rejections($proof, 'unconditional-persist/v1', $attempts);
});

it('rejects a sole foreign Persist despite valid owner authorization', function (): void {
    ConformanceProofControl::rejections('tests/Unit/Operations/UnconditionalPersistTest.php::rejects a sole foreign Persist despite valid owner authorization',
        'unconditional-persist/v1', ['foreign' => static fn () => compileUnconditionalPersist(unconditionalPersistStages(true), true, ['probe.persist' => 'test.foreign'])]);
});

it('rejects foreign Persist added to a core or plugin owner writer', function (): void {
    $proof = 'tests/Unit/Operations/UnconditionalPersistTest.php::rejects foreign Persist added to a core or plugin owner writer';
    $attempts = [];
    foreach (ConformanceProofControl::control($proof)['input']['modes'] as $mode => $plugin) {
        $attempts[$mode] = static function () use ($plugin): void {
            $foreign = StageDefinition::make('foreign.persist')->for('probe.write')->in(Phase::Persist)
                ->effects(Effects::Db)->handledBy(UnconditionalPersistProbe::class);
            $stages = unconditionalPersistStages($plugin);
            $operation = $plugin ? OperationChain::forPlugin('probe.write', 'test.owner', null) : new OperationChain('probe.write', $stages);
            (new PipelineCompiler)->compile([$operation], [...($plugin ? $stages : []), $foreign], [],
                stageOwners: array_fill_keys(array_column($stages, 'id'), 'test.owner') + ['foreign.persist' => 'test.foreign']);
        };
    }
    ConformanceProofControl::rejections($proof, 'unconditional-persist/v1', $attempts);
});

it('rejects missing foreign or conditional owner authorization', function (Phase $phase, string $violation): void {
    $stages = unconditionalPersistStages(true);
    $index = $phase === Phase::Authorize ? 0 : 1;
    $id = $stages[$index]->id;
    $owners = [];

    match ($violation) {
        'missing' => array_splice($stages, $index, 1),
        'foreign' => $owners[$id] = 'test.foreign',
        'requires' => $stages[$index] = $stages[$index]->requires('probe-capability'),
        'spaces' => $stages[$index] = $stages[$index]->onlyFor(space: 'site-a'),
        'channelTypes' => $stages[$index] = $stages[$index]->onlyFor(channelType: 'forum_topic'),
    };

    $code = $phase === Phase::Authorize ? 'PIPELINE_UNAUTHORIZED_OPERATION' : 'PLUGIN_OPERATION_UNLOCKED';
    expect(fn () => compileUnconditionalPersist($stages, true, $owners))->toThrow(InvalidPipelineException::class, $code);
})->with([Phase::Authorize, Phase::Reauthorize])->with(['missing', 'foreign', 'requires', 'spaces', 'channelTypes']);

it('retains conditional Project stages alongside the unconditional owner writer', function (): void {
    $stages = unconditionalPersistStages(true);
    $stages[] = StageDefinition::make('probe.project')->for('probe.write')->in(Phase::Project)->effects(Effects::Db)
        ->requires('probe-capability')->onlyFor(space: 'site-a', channelType: 'forum_topic')->handledBy(UnconditionalPersistProbe::class);

    expect(compileUnconditionalPersist($stages, true)->get('probe.write')->phase(Phase::Project)[0]->requires)->toBe('probe-capability');
});
