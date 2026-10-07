<?php

declare(strict_types=1);

use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Pipeline\UnsafePipelineOverrides;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;

use function Chatom\Tests\Unit\Operations\Pipeline\Support\compile;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\expectedSection;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\invalidContributions;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\operations;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\plugins;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\stageClass;

require_once __DIR__.'/Support/fixtures.php';

it('compiles the accepted core chain and anchored contributions', function (): void {
    $lines = array_map(static fn (string $line): string => str_replace('Chatom\\Tests\\Unit\\Operations\\Pipeline\\Support\\Stages\\', '', $line), compile(plugins())->describe());
    expect(implode("\n", $lines))->toBe(expectedSection(1))->and($lines)->toHaveCount(21);
});

it('is deterministic across registration order', function (bool $reverse): void {
    $stages = plugins();
    $permuted = $reverse ? array_reverse($stages) : [$stages[3], $stages[1], $stages[5], $stages[0], $stages[4], $stages[2]];
    expect(compile($permuted)->describe())->toBe(compile($stages)->describe());
})->with([true, false]);

it('reports every problem in one sorted exception', function (): void {
    try {
        compile(invalidContributions(), ['message.send:core.nope' => stageClass('x.y')]);
        test()->fail('Invalid contributions compiled.');
    } catch (InvalidPipelineException $exception) {
        $lines = explode("\n", expectedSection(3));
        array_shift($lines);
        expect($exception->problems())->toBe(array_map(static fn (string $line): string => substr($line, 3), $lines))
            ->and($exception->errorCode())->toBe('invalid_pipeline');
    }
});

it('rejects stages after a terminal core stage', function (): void {
    $stage = StageDefinition::make('x.after-rate-limit')->for('message.send')->in(Phase::Validate)->after('core.rate-limit')->handledBy(stageClass('x.y'));

    try {
        compile([$stage]);
        test()->fail('Terminal phase was reopened.');
    } catch (InvalidPipelineException $exception) {
        expect($exception->problems())->toBe([
            'message.send/validate: ordering cycle between [core.rate-limit, x.after-rate-limit]',
            'x.after-rate-limit: cannot run after [core.rate-limit], which closes phase [validate]',
        ]);
    }
});

it('permits only the internal targeted unsafe replacement', function (): void {
    $overrides = (new UnsafePipelineOverrides)->unsafeReplace('message.send', 'core.authorize-sender', stageClass('test.allow-all'));
    expect(compile(plugins(), $overrides->replacements())->get('message.send')->stages[1]->handler)->toBe(stageClass('test.allow-all'));
});

it('requires exactly one core persist stage', function (): void {
    $operation = operations()[0];
    $stages = array_values(array_filter($operation->stages, static fn (StageDefinition $stage): bool => $stage->phase !== Phase::Persist));
    (new PipelineCompiler)->compile([new OperationChain('message.send', $stages)], [], []);
})->throws(InvalidPipelineException::class, 'needs exactly one core Persist stage, has 0');

it('resets errors between compilations', function (): void {
    $compiler = new PipelineCompiler;

    try {
        $compiler->compile([], invalidContributions(), []);
    } catch (InvalidPipelineException) {
    }
    expect($compiler->compile(operations(), plugins(), ['attachments'])->describe())->toBe(compile(plugins())->describe());
});

it('rejects contributed database effects before receipt work while preserving core locks', function (): void {
    $stage = StageDefinition::make('plugin.write-lock')->for('message.send')->in(Phase::Lock)->effects(Effects::Db)->handledBy(stageClass('x.y'));
    expect(compile([])->get('message.send')->phase(Phase::Lock)[0]->id)->toBe('core.lock-channel')
        ->and(fn () => compile([$stage]))->toThrow(InvalidPipelineException::class, 'phase [lock] reserves database effects for core locks');
});

it('aggregates missing core handlers instead of failing during typed stage assembly', function (): void {
    $chains = [
        new OperationChain('message.send', [StageDefinition::make('core.send-persist')->in(Phase::Persist)]),
        new OperationChain('message.edit', [StageDefinition::make('core.edit-persist')->in(Phase::Persist)]),
    ];

    try {
        (new PipelineCompiler)->compile($chains, [], []);
        test()->fail('Expected invalid pipeline');
    } catch (InvalidPipelineException $exception) {
        expect($exception->problems())->toBe([
            'core.edit-persist: has no handler (handledBy())',
            'core.send-persist: has no handler (handledBy())',
        ]);
    }
});
