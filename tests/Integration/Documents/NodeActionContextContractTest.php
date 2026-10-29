<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Pipeline\ApplyNodeAction;
use Chatom\Documents\Internal\Pipeline\AuthorizeInteraction;
use Chatom\Documents\Internal\Pipeline\LockMessageChannel;
use Chatom\Documents\Internal\Pipeline\NodeActionOutcome;
use Chatom\Documents\Internal\Pipeline\NodeActionReceipts;
use Chatom\Documents\Internal\Pipeline\NodeActions;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Fixtures\Documents\ActionOwner;
use Chatom\Tests\Fixtures\Operations\HandleOperation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);

it('persists and reconciles owner rows through the authorized core document Project lifecycle', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    $actor = app(ActorDirectory::class)->resolve(PortRows::viewer());
    $instance = (string) Str::uuid();
    $document = MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'extension', 'attrs' => ['ext' => 'probe.action', 'instanceId' => $instance, 'version' => 1, 'fallbackText' => 'probe', 'data' => ['seed' => 1]]]]]);
    $message = app(MessageService::class)->send(new SendMessageInput($channel->getKey(), $actor, '', $document));
    expect(json_decode(DB::table('p22_owned_nodes')->where('message_id', $message->getKey())->value('data'), true))->toBe(['seed' => 1]);
    $empty = MessageDocument::fromArray(['type' => 'doc', 'content' => []]);
    app(MessageService::class)->edit($message, new EditMessageInput(body: '', content: $empty, expectedRevision: $message->revision), $actor);
    expect(DB::table('p22_owned_nodes')->where('message_id', $message->getKey())->count())->toBe(0)->and(ActionOwner::$mutations)->toBe(0);
});

beforeEach(function (): void {
    Schema::create('p22_owned_nodes', function (Blueprint $table): void {
        $table->string('message_id');
        $table->string('instance_id');
        $table->string('channel_id');
        $table->text('data');
        $table->primary(['message_id', 'instance_id']);
    });
    $definition = NodeDefinition::make('probe.action')->stateStore(ActionOwner::class, 'probe.schema')->interactive(ActionOwner::class);
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with($definition));
    ActionOwner::$reads = ActionOwner::$mutations = ActionOwner::$projections = 0;
    ActionOwner::$values = [];
});

function ownedActionInput(mixed $value, string $action = 'vote'): NodeActionInput
{
    $channel = PortRows::channel();
    PortRows::seat($channel);
    $message = PortRows::message($channel);
    $instance = (string) Str::uuid();
    $message->update(['content' => ['type' => 'doc', 'content' => [['type' => 'extension', 'attrs' => ['ext' => 'probe.action', 'instanceId' => $instance, 'version' => 1, 'data' => []]]]]]);
    DB::table('p22_owned_nodes')->insert(['message_id' => $message->getKey(), 'instance_id' => $instance, 'channel_id' => $channel->getKey(), 'data' => '{}']);

    return new NodeActionInput($message->getKey(), $channel->getKey(), 'default', $instance, $action, $value, app(ActorDirectory::class)->resolve(PortRows::viewer()), (string) Str::uuid());
}

function runOwnedAction(NodeActionInput $input, array $overrides = []): RunningOperation
{
    return HandleOperation::run(array_replace([
        'lock' => fn ($context) => app(LockMessageChannel::class)->handle($context),
        'reauthorize' => fn ($context) => app(AuthorizeInteraction::class)->handle($context),
        'persist' => fn ($context) => app(ApplyNodeAction::class)->handle($context),
    ], $overrides), $input, NodeActionReceipts::class, 'node.act');
}

it('passes exact JSON action values and stable action IDs through the authorized owner seam', function (mixed $value, string $action): void {
    $input = ownedActionInput($value, $action);
    $run = runOwnedAction($input);
    expect(ActionOwner::$values)->toBe([[$action, $value, 'reader']])
        ->and($run->get(NodeActionOutcome::class)->state['value'])->toBe($value)
        ->and(ActionOwner::$mutations)->toBe(1)
        ->and(ActionOwner::$projections)->toBe(0)
        ->and($run->get(OutboxIntents::class)->all())->toHaveCount(1);
})->with([[null, 'close'], [false, 'vote'], [7, 'vote'], [1.25, 'vote'], ['option-a', 'vote'], [['option-a', 'option-b'], 'vote'], [['option' => 'a', 'selected' => true], 'vote']]);

it('replays the committed receipt through current read-only projection without a second mutation or event', function (): void {
    $input = ownedActionInput(['option-a', 'option-b']);
    runOwnedAction($input);
    DB::beginTransaction();
    DB::table('p22_owned_nodes')->where('message_id', $input->messageId)->first();

    if (DB::getDriverName() === 'sqlite') {
        DB::table('p22_owned_nodes')->where('message_id', $input->messageId)->update(['data' => '{"current":42}']);
    } else {
        config(['database.connections.p22_owner_current' => DB::connection()->getConfig()]);
        DB::connection('p22_owner_current')->table('p22_owned_nodes')->where('message_id', $input->messageId)->update(['data' => '{"current":42}']);
    }

    try {
        $run = runOwnedAction($input);
    } finally {
        DB::rollBack();
        DB::purge('p22_owner_current');
    }
    expect(ActionOwner::$mutations)->toBe(1)->and(ActionOwner::$projections)->toBe(1)
        ->and($run->get(NodeActionOutcome::class)->state)->toBe(['instanceId' => $input->instanceId, 'current' => 42])
        ->and($run->has(OutboxIntents::class))->toBeFalse();
});

it('rejects missing authorization wrong phase and stale frames before any owner SQL', function (string $case): void {
    $proofObservations = [];
    $input = ownedActionInput('a');
    $before = ActionOwner::$reads;
    $overrides = match ($case) {
        'authorization' => ['reauthorize' => fn () => null],
        'phase' => ['reauthorize' => fn ($context) => app(NodeActions::class)->applyOwned($context)],
        'stale' => ['lock' => function ($context): void {
            DB::beginTransaction();
            app(LockMessageChannel::class)->handle($context);
            DB::rollBack();
        }],
    };
    expect(ConformanceProofControl::observeException(fn () => runOwnedAction($input, $overrides), $proofObservations, 'attempt-1'))->toThrow(LogicException::class);
    expect(ActionOwner::$reads)->toBe($before)->and(ActionOwner::$mutations)->toBe(0);
    ConformanceProofControl::verifyExceptions('tests/Integration/Documents/NodeActionContextContractTest.php::rejects missing authorization wrong phase and stale frames before any owner SQL', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with(['authorization', 'phase', 'stale']);

it('rolls owner state and message operation back together when Project fails', function (): void {
    $input = ownedActionInput('a');
    expect(fn () => runOwnedAction($input, ['project' => fn () => throw new RuntimeException('projection failed')]))->toThrow(RuntimeException::class, 'projection failed');
    expect(DB::table('p22_owned_nodes')->where('message_id', $input->messageId)->value('data'))->toBe('{}');
});

it('rejects wrong server actor space key and compiled owner before delegation', function (string $case): void {
    $proofObservations = [];
    $input = ownedActionInput('a');
    $overrides = [];

    if ($case === 'actor') {
        $input = new NodeActionInput($input->messageId, $input->channelId, $input->space, $input->instanceId, $input->actionId, $input->value, app(ActorDirectory::class)->resolve(PortRows::viewer('outsider')), $input->idempotencyKey);
    } elseif ($case === 'space') {
        $input = new NodeActionInput($input->messageId, $input->channelId, 'forum', $input->instanceId, $input->actionId, $input->value, $input->actor, $input->idempotencyKey);
    } elseif ($case === 'key') {
        $input = new NodeActionInput($input->messageId, $input->channelId, $input->space, (string) Str::uuid(), $input->actionId, $input->value, $input->actor, $input->idempotencyKey);
    } else {
        $overrides['reauthorize'] = function ($context): void {
            app(AuthorizeInteraction::class)->handle($context);
            app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with(NodeDefinition::make('probe.action')->stateStore(ActionOwner::class, 'other-owner.schema')->interactive(ActionOwner::class)));
        };
    }
    expect(ConformanceProofControl::observeException(fn () => runOwnedAction($input, $overrides), $proofObservations, 'attempt-1'))->toThrow(in_array($case, ['space', 'key'], true) ? ExtensionInstanceNotFoundException::class : LogicException::class);
    expect(ActionOwner::$reads)->toBe(0)->and(ActionOwner::$mutations)->toBe(0);
    $exception = $proofObservations['attempt-1'];
    $missing = [];

    if ($case === 'key') {
        preg_match('/^Message \\[([^\\]]+)\\] (carries no extension instance) \\[([^\\]]+)\\]\\.$/', $exception['message'], $missing);
    }
    $diagnostic = $missing[2] ?? $exception['message'];
    ConformanceProofControl::verify('tests/Integration/Documents/NodeActionContextContractTest.php::rejects wrong server actor space key and compiled owner before delegation', 'node-action-authority/v1', [
        'exception_class' => $exception['class'], 'message_matches' => $case === 'key' ? ($missing[1] ?? null) === (string) $input->messageId : null,
        'instance_matches' => $case === 'key' ? ($missing[3] ?? null) === (string) $input->instanceId : null,
        'outcome' => $exception === null ? 'accepted' : 'rejected', 'diagnostic' => $diagnostic,
    ], $this->dataName());
})->with(['actor', 'space', 'key', 'owner']);
