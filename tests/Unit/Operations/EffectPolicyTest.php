<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Forum\ForumPlugin;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Pipeline\CompiledPipelines;
use Chatom\Operations\Internal\Pipeline\CompiledStage;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Operations\NormalizedHandleCommand;
use Chatom\Tests\Fixtures\Plugins\Ops\OpsPlugin;
use Chatom\Tests\Fixtures\Plugins\Ops\PersistTouch;
use Chatom\Tests\Unit\Plugins\Identity\Handler;
use Chatom\Tests\Unit\Plugins\Identity\OwnerPlugin;
use Chatom\Tests\Unit\Plugins\Identity\RuntimeStage;

it('retains effect rejection through typed contribution graph composition', function (): void {
    require_once dirname(__DIR__).'/Plugins/Support/plugins.php';
    require_once dirname(__DIR__).'/Plugins/Support/identities.php';
    $plugin = OwnerPlugin::define(new PluginManifest('fixture.identity'), static function (PluginRegistrar $r): void {
        \Chatom\Tests\Unit\Plugins\Identity\registerOperation($r);
        $r->outboxConsumerDefinition(new OutboxConsumerDefinition('fixture.handler', Handler::class));
        $r->stage(StageDefinition::make('fixture.delivery')->for('identity.write')->in(Phase::Validate)->effects(Effects::Dispatch)->handledBy(RuntimeStage::class));
    });
    expect(fn () => (new PluginGraphCompiler)->compile([$plugin]))
        ->toThrow(InvalidPluginGraphException::class, 'effects [dispatch] are not allowed in phase [validate]');
    ConformanceProofControl::rejections('tests/Unit/Operations/EffectPolicyTest.php::retains effect rejection through typed contribution graph composition', 'effect-policy/v1', ['compile' => fn () => (new PluginGraphCompiler)->compile([$plugin])]);

});

function compileEffectPolicy(StageDefinition $stage, bool $plugin = true): CompiledPipelines
{
    $operation = new OperationChain('probe.write', [
        StageDefinition::make('core.persist')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistTouch::class),
    ]);

    return (new PipelineCompiler)->compile([$operation], [$stage], [], stageOwners: $plugin ? [$stage->id => 'test.plugin'] : []);
}

it('refuses normalized identity changes late command replacement and duplicate exact-class facts', function (): void {
    $proofObservations = [];
    $context = new RunningOperation(new OperationStart(
        'probe.write', 'identity', SpaceId::from('default'), 'main', ActorRef::of('user', 'reader'), ActorKind::Human,
        new NormalizedHandleCommand('raw'),
    ));
    $context->enter(Phase::Validate, 'core.normalize');
    foreach ([['space' => 'other'], ['actor' => 'outsider'], ['channel' => 'two']] as $identity) {
        expect(ConformanceProofControl::observeException(fn () => $context->replaceCommand(new NormalizedHandleCommand('new', ...$identity)), $proofObservations, 'attempt-1'))
            ->toThrow(PipelineViolationException::class, 'PIPELINE_IDENTITY_CHANGED');
    }
    foreach ([Phase::Lock, Phase::Persist] as $phase) {
        $context->enter($phase, 'core.late');
        expect(ConformanceProofControl::observeException(fn () => $context->replaceCommand(new NormalizedHandleCommand('late')), $proofObservations, 'attempt-2'))
            ->toThrow(PipelineViolationException::class, 'only prepare and validate');
    }
    $context->put(new stdClass);
    expect(ConformanceProofControl::observeException(fn () => $context->put(new stdClass), $proofObservations, 'attempt-3'))->toThrow(PipelineViolationException::class, 'overwrote');
    ConformanceProofControl::verifyExceptions('tests/Unit/Operations/EffectPolicyTest.php::refuses normalized identity changes late command replacement and duplicate exact-class facts', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('allows bounded admission only before the transaction and dispatch only after commit', function (Phase $phase): void {
    $admission = in_array($phase, [Phase::Prepare, Phase::Authorize, Phase::Validate], true);

    expect($phase->allows(Effects::Admission))->toBe($admission)
        ->and($phase->allows(Effects::Dispatch))->toBe($phase === Phase::AfterCommit)
        ->and($phase->allows(Effects::None))->toBeTrue()
        ->and($phase->allows(Effects::Db))->toBe(in_array($phase, [Phase::Lock, Phase::Persist, Phase::Project, Phase::Record], true))
        ->and($phase->allows(Effects::External))->toBe(in_array($phase, [Phase::Prepare, Phase::Authorize, Phase::Validate, Phase::AfterCommit], true));
})->with(Phase::cases());

it('retains the deprecated External case and its backing value for legacy declarations', function (): void {
    $case = new ReflectionEnumUnitCase(Effects::class, 'External');

    expect($case->getDocComment())->toContain('@deprecated', 'Host-only compatibility', 'Use Admission or Dispatch')
        ->and(Effects::from('external'))->toBe(Effects::External);
});

it('preserves legacy host and plugin compilation and cache behavior in every phase', function (Phase $phase, bool $plugin): void {
    $stage = StageDefinition::make('plugin.legacy')->for('probe.write')->in($phase)->effects(Effects::External)->handledBy(PersistTouch::class);
    $allowed = $phase === Phase::AfterCommit || (! $plugin && in_array($phase, [Phase::Prepare, Phase::Authorize, Phase::Validate], true));

    if ($allowed) {
        $pipelines = compileEffectPolicy($stage, plugin: $plugin);
        $codec = new DefinitionsCodec;
        $cached = $codec->decode($codec->encode($pipelines));

        expect($cached)->toBeInstanceOf(CompiledPipelines::class)
            ->and($pipelines->get('probe.write')->phase($phase)[0]->effects)->toBe(Effects::External)
            ->and($cached->get('probe.write')->phase($phase)[0]->effects)->toBe(Effects::External)
            ->and($cached->describe())->toBe($pipelines->describe());

        return;
    }

    $message = in_array($phase, [Phase::Prepare, Phase::Authorize, Phase::Validate], true)
        ? 'plugin.legacy: legacy effects [external] before commit are host-only'
        : "plugin.legacy: effects [external] are not allowed in phase [{$phase->value}]";

    expect(fn () => compileEffectPolicy($stage, plugin: $plugin))->toThrow(InvalidPipelineException::class, $message);
})->with(Phase::cases())->with(['host' => false, 'plugin' => true]);

it('compiles explicit admission and after-commit dispatch contributions', function (Phase $phase, Effects $effect): void {
    $stage = StageDefinition::make('plugin.effect')->for('probe.write')->in($phase)->effects($effect)->handledBy(PersistTouch::class);
    $pipelines = compileEffectPolicy($stage);
    $codec = new DefinitionsCodec;
    $cached = $codec->decode($codec->encode($pipelines));
    assert($cached instanceof CompiledPipelines);

    expect($pipelines->get('probe.write')->phase($phase)[0]->effects)->toBe($effect)
        ->and($cached->get('probe.write')->phase($phase)[0]->effects)->toBe($effect)
        ->and($cached->describe())->toBe($pipelines->describe());
    ConformanceProofControl::verify('tests/Unit/Operations/EffectPolicyTest.php::compiles explicit admission and after-commit dispatch contributions', 'effect-policy-compile/v1', [
        'phase' => $phase->value, 'declared' => $effect->value,
        'compiled' => $pipelines->get('probe.write')->phase($phase)[0]->effects->value,
        'cached' => $cached->get('probe.write')->phase($phase)[0]->effects->value,
        'cached_describe_equals_compiled' => $cached->describe() === $pipelines->describe(),
        'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : (string) $this->dataName());
})->with([
    'prepare admission' => [Phase::Prepare, Effects::Admission],
    'authorize admission' => [Phase::Authorize, Effects::Admission],
    'validate admission' => [Phase::Validate, Effects::Admission],
    'dispatch' => [Phase::AfterCommit, Effects::Dispatch],
    'legacy dispatch' => [Phase::AfterCommit, Effects::External],
]);

it('rejects business delivery before commit including third-party Validate', function (Phase $phase): void {
    $proofObservations = [];
    $stage = StageDefinition::make('plugin.deliver')->for('probe.write')->in($phase)->effects(Effects::Dispatch)->handledBy(PersistTouch::class);

    expect(ConformanceProofControl::observeException(fn () => compileEffectPolicy($stage), $proofObservations, 'attempt-1'))->toThrow(
        InvalidPipelineException::class,
        "plugin.deliver: effects [dispatch] are not allowed in phase [{$phase->value}]",
    );
    ConformanceProofControl::verifyExceptions('tests/Unit/Operations/EffectPolicyTest.php::rejects business delivery before commit including third-party Validate', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with(array_values(array_filter(Phase::cases(), static fn (Phase $phase): bool => $phase !== Phase::AfterCommit)));

it('rejects declared network queue and filesystem I/O throughout Lock to Record', function (Phase $phase, Effects $effect): void {
    // Dispatch covers network, queue and FS; legacy External and admission cannot bypass the transaction rule.
    $stage = StageDefinition::make('plugin.io')->for('probe.write')->in($phase)->effects($effect)->handledBy(PersistTouch::class);

    expect(fn () => compileEffectPolicy($stage))->toThrow(
        InvalidPipelineException::class,
        "plugin.io: effects [{$effect->value}] are not allowed in phase [{$phase->value}]",
    );
    ConformanceProofControl::rejections('tests/Unit/Operations/EffectPolicyTest.php::rejects declared network queue and filesystem I/O throughout Lock to Record', 'effect-policy/v1', ['compile' => fn () => compileEffectPolicy($stage)], $this->dataName());

})->with([Phase::Lock, Phase::Reauthorize, Phase::Persist, Phase::Project, Phase::Record])
    ->with([Effects::Admission, Effects::Dispatch, Effects::External]);

it('requires explicit admission for plugin pretransaction legacy External while retaining host compatibility', function (Phase $phase): void {
    $proofObservations = [];
    $stage = StageDefinition::make('plugin.legacy')->for('probe.write')->in($phase)->effects(Effects::External)->handledBy(PersistTouch::class);

    expect(compileEffectPolicy($stage, plugin: false)->get('probe.write')->phase($phase)[0]->effects)->toBe(Effects::External)
        ->and(ConformanceProofControl::observeException(fn () => compileEffectPolicy($stage), $proofObservations, 'attempt-1'))->toThrow(
            InvalidPipelineException::class,
            'plugin.legacy: legacy effects [external] before commit are host-only; declare bounded [admission] I/O',
        );
    ConformanceProofControl::verifyExceptions('tests/Unit/Operations/EffectPolicyTest.php::requires explicit admission for plugin pretransaction legacy External while retaining host compatibility', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with([Phase::Prepare, Phase::Authorize, Phase::Validate]);

it('rejects admission after commit rather than disguising business delivery as admission', function (): void {
    $stage = StageDefinition::make('plugin.admission')->for('probe.write')->in(Phase::AfterCommit)
        ->effects(Effects::Admission)->handledBy(PersistTouch::class);

    expect(fn () => compileEffectPolicy($stage))->toThrow(InvalidPipelineException::class, 'effects [admission] are not allowed in phase [after_commit]');
});

it('keeps contributed database writes in Project and Record and core locks intact', function (Phase $phase, bool $allowed): void {
    $stage = StageDefinition::make('plugin.write')->for('probe.write')->in($phase)->effects(Effects::Db)->handledBy(PersistTouch::class);

    if ($allowed) {
        expect(compileEffectPolicy($stage)->get('probe.write')->phase($phase)[0]->effects)->toBe(Effects::Db);
    } else {
        expect(fn () => compileEffectPolicy($stage))->toThrow(InvalidPipelineException::class);
    }
})->with(array_map(static fn (Phase $phase): array => [$phase, in_array($phase, [Phase::Project, Phase::Record], true)], Phase::cases()));

it('uses explicit effect metadata in real first-party declarations with owner operations intact', function (): void {
    $registrar = new PluginRegistrar(ForumPlugin::ID);
    (new ForumPlugin)->contribute($registrar);
    $declarations = $registrar->declarations();
    $operations = CoreOperations::definitions();

    foreach ($declarations['operations'] as $operation) {
        $operations[] = OperationChain::forPlugin($operation->id, ForumPlugin::ID, $operation->receipts);
    }

    $stages = [...$declarations['stages'], ...BroadcastingPlugin::stages()];
    $owners = array_fill_keys(array_column($declarations['stages'], 'id'), ForumPlugin::ID);
    $pipelines = (new PipelineCompiler)->compile($operations, $stages, [], stageOwners: $owners);
    $send = $pipelines->get('message.send');
    $admission = array_values(array_filter($send->phase(Phase::Validate), static fn (CompiledStage $stage): bool => $stage->id === 'core.rate-limit'));

    expect($admission)->toHaveCount(1)->and($admission[0]->effects)->toBe(Effects::Admission);
    $proofEffects = [];

    foreach ($pipelines->pipelines as $pipeline) {
        foreach ($pipeline->stages as $stage) {
            $proofEffects[$stage->phase->value][$stage->effects->value] = $stage->effects->value;
            expect($stage->effects)->not->toBe(Effects::External);

            if ($stage->phase === Phase::AfterCommit) {
                expect($stage->effects)->toBe(Effects::Dispatch);
            }
        }
    }
    ksort($proofEffects);
    $proofEffects = array_map(static fn (array $effects): array => array_values(array_unique($effects)), array_map(static function (array $effects): array {
        sort($effects);

        return $effects;
    }, $proofEffects));
    ConformanceProofControl::verify('tests/Unit/Operations/EffectPolicyTest.php::uses explicit effect metadata in real first-party declarations with owner operations intact', 'effect-policy-first-party/v1', [
        'rate_limit_stage' => ['count' => count($admission), 'effects' => $admission[0]->effects->value],
        'effects_by_phase' => $proofEffects,
        'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('rejects a foreign sole writer or missing owner authorization despite legal database effects', function (string $violation): void {
    $registrar = new PluginRegistrar('test.ops');
    (new OpsPlugin)->contribute($registrar);
    $stages = $registrar->declarations()['stages'];
    $owners = array_fill_keys(array_column($stages, 'id'), 'test.ops');
    $message = match ($violation) {
        'foreign writer' => 'ops.persist: phase [persist] holds only the core write',
        'authorize' => 'PIPELINE_UNAUTHORIZED_OPERATION',
        'reauthorize' => 'PLUGIN_OPERATION_UNLOCKED',
    };

    if ($violation === 'foreign writer') {
        $owners['ops.persist'] = 'test.other';
    } else {
        $owners['ops.'.$violation] = 'test.other';
    }

    expect(fn () => (new PipelineCompiler)->compile(
        [OperationChain::forPlugin('ops.touch', 'test.ops', null)],
        $stages,
        [],
        stageOwners: $owners,
    ))->toThrow(InvalidPipelineException::class, $message);
    ConformanceProofControl::rejections('tests/Unit/Operations/EffectPolicyTest.php::rejects a foreign sole writer or missing owner authorization despite legal database effects', 'effect-policy/v1', ['compile' => fn () => (new PipelineCompiler)->compile([OperationChain::forPlugin('ops.touch', 'test.ops', null)], $stages, [], stageOwners: $owners)], $this->dataName());

})->with(['foreign writer', 'authorize', 'reauthorize']);

it('rejects conditional Persist stages despite legal database effects', function (string $filter): void {
    $persist = StageDefinition::make('core.persist')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistTouch::class);
    $persist = match ($filter) {
        'requires' => $persist->requires('test.feature'),
        'spaces' => $persist->onlyFor(space: 'default'),
        'channelTypes' => $persist->onlyFor(channelType: 'team'),
    };

    expect(fn () => (new PipelineCompiler)->compile([new OperationChain('probe.write', [$persist])], [], ['test.feature']))
        ->toThrow(InvalidPipelineException::class, 'core.persist: phase [persist] must be unconditional; requires, spaces and channelTypes are forbidden');
})->with(['requires', 'spaces', 'channelTypes']);
