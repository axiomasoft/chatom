<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Pipeline\CompiledStage;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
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

/**
 * The compiler and context rules of contracts#operations (D3, O2.5) for every registered operation: the core final
 * validators close Validate, a plugin operation authorizes, re-authorizes under its locks and writes once, and a
 * normalized command keeps the identity it started with.
 */
function rulesActor(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Rules '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function rulesSend(?Actor $sender = null, string $channel = '41', ?string $space = null, ?string $receipt = 'r-1', string $body = 'hello'): SendMessageInput
{
    return new SendMessageInput(channelId: $channel, sender: $sender ?? rulesActor('7'), body: $body, space: $space, clientMessageId: $receipt);
}

function rulesRun(SendMessageInput $command, Phase $phase = Phase::Validate): RunningOperation
{
    $operation = new RunningOperation(new OperationStart(
        operation: 'message.send', operationId: 'rules', space: SpaceId::from('default'), connection: 'testing',
        actor: ActorRef::of('user', '7'), origin: ActorKind::Human, command: $command, channelType: 'team',
    ));
    $operation->enter($phase, 'test.rules');

    return $operation;
}

/** @param  list<StageDefinition>  $contributed */
function rulesCompile(array $contributed, array $operations = [], array $owners = []): array
{
    try {
        (new PipelineCompiler)->compile([...CoreOperations::definitions(), ...$operations], $contributed, [], stageOwners: $owners);
    } catch (InvalidPipelineException $exception) {
        return $exception->problems();
    }

    return [];
}

it('closes Validate of every registered operation with its core final validators', function (): void {
    $pipelines = app(RuntimeDefinitions::class)->pipelines->pipelines;
    $checked = 0;

    foreach ($pipelines as $id => $pipeline) {
        $validate = array_map(static fn (CompiledStage $stage): string => $stage->id, $pipeline->phase(Phase::Validate));
        $finals = array_keys(array_filter($validate, static fn (string $stage): bool => str_starts_with($stage, 'core.validate-final-')));

        if ($finals === []) {
            continue;
        }

        $checked++;
        $tail = array_slice($validate, min($finals));

        expect(array_filter($tail, static fn (string $stage): bool => ! str_starts_with($stage, 'core.')))->toBe([], "{$id}: a contributed stage runs among or after the final validators");
    }

    expect($checked)->toBeGreaterThanOrEqual(2);
});

it('authorizes, re-authorizes and persists every registered plugin operation through its owner', function (): void {
    $pipelines = app(RuntimeDefinitions::class)->pipelines->pipelines;

    foreach ($pipelines as $id => $pipeline) {
        if ($pipeline->owner === null) {
            continue;
        }

        $owned = static fn (Phase $phase): array => array_filter(
            $pipeline->phase($phase),
            static fn (CompiledStage $stage): bool => $stage->owner === $pipeline->owner && $stage->requires === null && $stage->spaces === [] && $stage->channelTypes === [],
        );

        expect($owned(Phase::Authorize))->not->toBe([], "{$id}: no owner Authorize")
            ->and($owned(Phase::Reauthorize))->not->toBe([], "{$id}: no owner Reauthorize")
            ->and($pipeline->phase(Phase::Persist))->toHaveCount(1)
            ->and($owned(Phase::Persist))->toHaveCount(1);
    }
});

it('does not compile a contributed stage after a core final validator', function (string $operation, string $anchor): void {
    $stage = StageDefinition::make('x.late')->for($operation)->in(Phase::Validate)->after($anchor)->handledBy(RulesNoopStage::class);

    expect(rulesCompile([$stage]))->toContain("x.late: cannot run after [{$anchor}], which closes phase [validate]");
})->with([
    ['message.send', 'core.validate-final-content'],
    ['message.send', 'core.validate-final-length'],
    ['message.send', 'core.validate-final-references'],
    ['message.send', 'core.validate-final-mentions'],
    ['message.edit', 'core.validate-final-edit'],
]);

it('does not compile a plugin operation without an owner Reauthorize stage', function (): void {
    $authorize = StageDefinition::make('ops.authorize')->for('ops.touch')->in(Phase::Authorize)->handledBy(RulesNoopStage::class);
    $persist = StageDefinition::make('ops.persist')->for('ops.touch')->in(Phase::Persist)->effects(Effects::Db)->handledBy(RulesNoopStage::class);
    $owners = ['ops.authorize' => 'test.ops', 'ops.persist' => 'test.ops'];

    expect(rulesCompile([$authorize, $persist], [OperationChain::forPlugin('ops.touch', 'test.ops', null)], $owners))
        ->toBe(['ops.touch: PLUGIN_OPERATION_UNLOCKED a plugin operation needs an unconditional [reauthorize] stage of its plugin']);
});

it('refuses a replaced command that changes the identity of the operation', function (Closure $replacement, string $rule): void {
    $operation = rulesRun(rulesSend());

    expect(fn () => $operation->replaceCommand($replacement()))->toThrow(PipelineViolationException::class, $rule);
})->with([
    'actor' => [fn (): SendMessageInput => rulesSend(sender: rulesActor('8')), 'PIPELINE_IDENTITY_CHANGED changed the identity of the command [actor]'],
    'target channel' => [fn (): SendMessageInput => rulesSend(channel: '42'), 'PIPELINE_IDENTITY_CHANGED changed the identity of the command [channel]'],
    'receipt key' => [fn (): SendMessageInput => rulesSend(receipt: 'r-2'), 'PIPELINE_IDENTITY_CHANGED changed the identity of the command [receipt]'],
    'space' => [fn (): SendMessageInput => rulesSend(space: 'other'), 'PIPELINE_IDENTITY_CHANGED changed the target space of the operation'],
]);

it('keeps the channel type of the start when a normalization replaces the command', function (): void {
    $operation = rulesRun(rulesSend());
    $operation->replaceCommand(rulesSend(sender: rulesActor('7'), body: 'normalized'));

    expect($operation->channelType())->toBe('team')
        ->and($operation->command())->toBeInstanceOf(SendMessageInput::class)
        ->and($operation->command()->body)->toBe('normalized');
});

it('refuses a replaced command outside Prepare and Validate', function (Phase $phase): void {
    $operation = rulesRun(rulesSend(), $phase);

    expect(fn () => $operation->replaceCommand(rulesSend(body: 'late')))
        ->toThrow(PipelineViolationException::class, "replaced the command in phase [{$phase->value}]; only prepare and validate may");
})->with([Phase::Authorize, Phase::Lock, Phase::Reauthorize, Phase::Persist, Phase::Project, Phase::Record, Phase::AfterCommit]);

final class RulesNoopStage implements Stage
{
    public function handle(OperationContext $context): void {}
}
