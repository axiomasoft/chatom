<?php

declare(strict_types=1);

use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Tests\Fixtures\Plugins\Ops\OpsPlugin;
use Chatom\Tests\Fixtures\Plugins\Ops\PersistTouch;

it('rejects a Persist contributed by another plugin to an otherwise valid owner operation', function (): void {
    $registrar = new PluginRegistrar('test.ops');
    (new OpsPlugin)->contribute($registrar);
    $stages = $registrar->declarations()['stages'];
    $owners = array_fill_keys(array_map(static fn (StageDefinition $stage): string => $stage->id, $stages), 'test.ops');
    $operation = OperationChain::forPlugin('ops.touch', 'test.ops', null);
    $foreign = StageDefinition::make('other.persist')->for('ops.touch')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistTouch::class);

    expect((new PipelineCompiler)->compile([$operation], $stages, [], stageOwners: $owners)->get('ops.touch')->stages)->toHaveCount(5)
        ->and(fn () => (new PipelineCompiler)->compile(
            [$operation],
            [...$stages, $foreign],
            [],
            stageOwners: $owners + ['other.persist' => 'test.other'],
        ))->toThrow(InvalidPipelineException::class, 'other.persist: phase [persist] holds only the core write; write derived rows in [project]');
});

it('rejects a core operation with two Persist stages', function (): void {
    $first = StageDefinition::make('core.persist-first')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistTouch::class);
    $second = StageDefinition::make('core.persist-second')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistTouch::class);

    expect((new PipelineCompiler)->compile([new OperationChain('message.send', [$first])], [], [])->get('message.send')->stages)->toHaveCount(1)
        ->and(fn () => (new PipelineCompiler)->compile([new OperationChain('message.send', [$first, $second])], [], []))
        ->toThrow(InvalidPipelineException::class, 'message.send: needs exactly one core Persist stage, has 2');
});
