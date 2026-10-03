<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\UnsafePipelineOverrides;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Space;
use Chatom\Testkit\PipelineTesting;

use function Chatom\Tests\Unit\Operations\Pipeline\Support\compile;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\plugins;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\stageClass;

require_once dirname(__DIR__, 2).'/Unit/Operations/Pipeline/Support/fixtures.php';

function unknownOperationStage(string $id): StageDefinition
{
    return StageDefinition::make($id)->for('missing.operation')->in(Phase::Validate)->handledBy(stageClass('x.y'));
}

beforeEach(function (): void {
    $this->pipelineBaseline = app(RuntimeDefinitions::class);
    $this->pipelineCacheRoot = sys_get_temp_dir().'/chatom-pipeline-'.bin2hex(random_bytes(8));
    app()->useBootstrapPath($this->pipelineCacheRoot);
});

afterEach(function (): void {
    app()->instance(RuntimeDefinitions::class, $this->pipelineBaseline);
    app(DefinitionsLoader::class)->cache()->clear();

    if (is_dir($this->pipelineCacheRoot.'/cache')) {
        rmdir($this->pipelineCacheRoot.'/cache');
    }

    if (is_dir($this->pipelineCacheRoot)) {
        rmdir($this->pipelineCacheRoot);
    }
});

it('rejects a test plugin stage for an unknown operation', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.unknown')->for('missing.operation')->in(Phase::Validate)->handledBy(stageClass('x.y')));
    app(DefinitionsLoader::class)->load();
})->throws(InvalidPipelineException::class, 'unknown operation [missing.operation]');

it('optimizes the graph and resolves the runner and inspection command', function (): void {
    expect(app(OperationRunner::class))->toBeInstanceOf(OperationRunner::class);
    $live = app(RuntimeDefinitions::class)->pipelines->describe();
    $this->artisan('chatom:optimize')->assertExitCode(0);
    $loader = app(DefinitionsLoader::class);
    $data = require $loader->cache()->path();
    $cached = $loader->cache()->read($data['fingerprint']);
    expect($live)->not->toBeEmpty()
        ->and($cached->pipelines->describe())->toBe($live);
    $this->artisan('chatom:pipelines')->assertExitCode(0);
});

it('round trips a populated graph and hydrates it without compiling unknown live operations', function (): void {
    $original = app(RuntimeDefinitions::class);
    $pipelines = compile(plugins());
    $definitions = new RuntimeDefinitions($original->settings, $original->spaces, $original->capabilities, $original->digest, $original->schema, $original->unsafePaths, $pipelines);
    $codec = new DefinitionsCodec;
    expect($codec->decode($codec->encode($definitions)))->toEqual($definitions);

    // A stage for an unknown operation passes the plugin graph but fails the real pipeline compiler.
    // A successful load therefore proves hydration did not invoke PipelineCompiler.
    PipelineTesting::stage(app(), unknownOperationStage('test.hydrate'));
    $loader = app(DefinitionsLoader::class);
    // The loader's own cache identity (config roots, sections, context and schema component inputs); prepare() is private.
    $fingerprint = (new ReflectionMethod($loader, 'prepare'))->invoke($loader)[4];
    $loader->cache()->write($definitions, $fingerprint);
    expect($loader->load()->pipelines->describe())->toBe($pipelines->describe());
    app()->instance(RuntimeDefinitions::class, $loader->load());

    try {
        $this->artisan('chatom:pipelines message.send')->expectsOutput($pipelines->describe()[0])->assertExitCode(0);

        PipelineTesting::stage(app(), unknownOperationStage('test.recompile'));
        expect(fn () => $loader->load())->toThrow(InvalidPipelineException::class);
    } finally {
        // The Testbench teardown rolls the chatom migrations back from the live definitions.
        app()->instance(RuntimeDefinitions::class, $original);
        $loader->cache()->clear();
    }
});

it('never reads or writes a cache with bound unsafe overrides', function (): void {
    $this->artisan('chatom:optimize')->assertExitCode(0);
    app()->instance(UnsafePipelineOverrides::class, new UnsafePipelineOverrides);
    PipelineTesting::stage(app(), unknownOperationStage('test.unsafe'));
    expect(fn () => app(DefinitionsLoader::class)->load())->toThrow(InvalidPipelineException::class)
        ->and(fn () => app(DefinitionsLoader::class)->optimize())->toThrow(LogicException::class, 'Cannot cache');
});

it('pins space contributions after the final id is set and freezes them with definitions', function (): void {
    $stage = StageDefinition::make('app.validate')->for('message.send')->in(Phase::Validate)->onlyFor(space: 'other')->handledBy(stageClass('x.y'));
    $space = (new Space)->stage($stage)->id('site-a');
    expect($space->stages()[0]->spaces)->toBe(['site-a']);
    $frozen = $space->materialize([], [], 'uuid7', 'testing');
    expect($frozen->stages()[0]->spaces)->toBe(['site-a'])
        ->and(fn () => $frozen->stage($stage))->toThrow(FrozenDefinitionException::class);
});
