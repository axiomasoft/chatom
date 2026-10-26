<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Operations\Data\ReceiptReplay;
use Chatom\Operations\Data\ReceiptResource;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Internal\Pipeline\CompiledPipelines;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Operations\NormalizedHandleCommand;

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
    expect($context->command()->body)->toBe('raw')->and($context->get($first::class))->toBe($first)->and($context->get($second::class))->toBe($second);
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

it('preserves unconditional owner Authorize Reauthorize and sole Persist without constructing handlers', function (bool $plugin): void {
    $pipeline = compileUnconditionalPersist(unconditionalPersistStages($plugin), $plugin)->get('probe.write');
    $prefix = $plugin ? 'probe' : 'core';

    expect($pipeline->phase(Phase::Authorize)[0]->id)->toBe($prefix.'.authorize')
        ->and($pipeline->phase(Phase::Reauthorize)[0]->id)->toBe($prefix.'.reauthorize')
        ->and($pipeline->phase(Phase::Persist))->toHaveCount(1)
        ->and($pipeline->phase(Phase::Persist)[0]->id)->toBe($prefix.'.persist')
        ->and($pipeline->phase(Phase::Persist)[0]->requires)->toBeNull()
        ->and($pipeline->phase(Phase::Persist)[0]->spaces)->toBe([])
        ->and($pipeline->phase(Phase::Persist)[0]->channelTypes)->toBe([]);
})->with(['core' => false, 'plugin' => true]);

it('rejects every conditional sole Persist even with a known capability', function (bool $plugin, string $filter): void {
    $stages = unconditionalPersistStages($plugin);
    $stages[2] = match ($filter) {
        'requires' => $stages[2]->requires('probe-capability'),
        'spaces' => $stages[2]->onlyFor(space: 'site-a'),
        'channelTypes' => $stages[2]->onlyFor(channelType: 'forum_topic'),
    };

    expect(fn () => compileUnconditionalPersist($stages, $plugin))->toThrow(
        InvalidPipelineException::class,
        $stages[2]->id.': phase [persist] must be unconditional; requires, spaces and channelTypes are forbidden',
    );
})->with(['core' => false, 'plugin' => true])->with(['requires', 'spaces', 'channelTypes']);

it('rejects zero or two owner writers', function (bool $plugin, int $count): void {
    $stages = unconditionalPersistStages($plugin);

    if ($count === 0) {
        array_pop($stages);
    } else {
        $stages[] = StageDefinition::make(($plugin ? 'probe' : 'core').'.second-persist')->for('probe.write')
            ->in(Phase::Persist)->effects(Effects::Db)->handledBy(UnconditionalPersistProbe::class);
    }

    $message = $plugin
        ? "probe.write: a plugin operation needs exactly one [persist] stage of its plugin, has {$count}"
        : "probe.write: needs exactly one core Persist stage, has {$count}";
    expect(fn () => compileUnconditionalPersist($stages, $plugin))->toThrow(InvalidPipelineException::class, $message);
})->with(['core' => false, 'plugin' => true])->with([0, 2]);

it('rejects a sole foreign Persist despite valid owner authorization', function (): void {
    expect(fn () => compileUnconditionalPersist(unconditionalPersistStages(true), true, ['probe.persist' => 'test.foreign']))
        ->toThrow(InvalidPipelineException::class, 'probe.persist: phase [persist] holds only the core write');
});

it('rejects foreign Persist added to a core or plugin owner writer', function (bool $plugin): void {
    $foreign = StageDefinition::make('foreign.persist')->for('probe.write')->in(Phase::Persist)
        ->effects(Effects::Db)->handledBy(UnconditionalPersistProbe::class);
    $stages = unconditionalPersistStages($plugin);
    $operation = $plugin ? OperationChain::forPlugin('probe.write', 'test.owner', null) : new OperationChain('probe.write', $stages);

    expect(fn () => (new PipelineCompiler)->compile(
        [$operation],
        [...($plugin ? $stages : []), $foreign],
        [],
        stageOwners: array_fill_keys(array_column($stages, 'id'), 'test.owner') + ['foreign.persist' => 'test.foreign'],
    ))->toThrow(InvalidPipelineException::class, 'foreign.persist: phase [persist] holds only the core write');
})->with(['core' => false, 'plugin' => true]);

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
