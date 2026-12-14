<?php

declare(strict_types=1);

namespace Chatom\Tests\Unit\Operations\Pipeline\Support;

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Pipeline\CompiledPipelines;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationObserver;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Pipeline\ReceiptOutcome;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use LogicException;
use ReflectionClass;
use RuntimeException;
use Throwable;

final readonly class SendInput implements OperationCommand
{
    public function __construct(public ?string $space, public string $body, public ?string $clientKey = null) {}

    public function targetSpace(): ?string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['receipt' => $this->clientKey];
    }
}

final readonly class Persisted
{
    public function __construct(public string $id) {}
}

/** In-memory database with Laravel's afterCommit/savepoint semantics. */
final class FakeDb implements OperationTransactions
{
    /** @var list<string> */
    public array $rows = [];

    /** @var list<list<Closure>> callbacks per open level (index 0 = level 1) */
    private array $callbacks = [];

    private int $level = 0;

    public function transaction(string $connection, Closure $work): mixed
    {
        $snapshot = $this->rows;
        $start = $this->level;
        $this->level++;
        $this->callbacks[] = [];

        try {
            $result = $work();
        } catch (Throwable $e) {
            // Like SpaceTransactions::run(): roll back every level opened since the start, including one a
            // misbehaving stage leaked, so the connection is never left inside a transaction.
            $this->rows = $snapshot;
            $this->callbacks = array_slice($this->callbacks, 0, $start);
            $this->level = $start;
            Log::line("    db: rollback to level {$this->level}");

            throw $e;
        }
        $mine = array_pop($this->callbacks);
        $this->level--;

        if ($this->level === 0) {
            Log::line('    db: commit');
            foreach ($mine as $callback) {
                $callback();
            }
        } else {
            array_push($this->callbacks[$this->level - 1], ...$mine);
        }

        return $result;
    }

    public function afterCommitOnConnection(string $connection, Closure $callback): void
    {
        if ($this->level === 0) {
            $callback();

            return;
        }
        $this->callbacks[$this->level - 1][] = $callback;
    }

    public function rollBackTo(string $connection, int $level): void
    {
        $this->callbacks = array_slice($this->callbacks, 0, $level);
        $this->level = $level;
    }

    public function level(string $connection): int
    {
        return $this->level;
    }

    /** A raw begin a misbehaving stage might do. */
    public function begin(): void
    {
        $this->level++;
        $this->callbacks[] = [];
    }
}

final class Log
{
    /** @var list<string> */
    public static array $lines = [];

    public static function line(string $line): void
    {
        echo $line, "\n";
    }
}

abstract class ScriptedStage implements Stage
{
    /** @var array<class-string, string> */
    public static array $script = [];

    public static FakeDb $db;

    public function handle(OperationContext $context): void
    {
        $action = self::$script[static::class] ?? 'pass';
        $name = strtolower(str_replace('_', '-', substr(strrchr(static::class, '\\'), 1)));
        Log::line("  {$context->phase()->value}: {$name} (tx level ".self::$db->level('main').", action {$action})");
        match ($action) {
            'pass' => null,
            'persist' => $this->persist($context),
            'project' => self::$db->rows[] = 'mention:'.$context->get(Persisted::class)->id,
            'outbox' => self::$db->rows[] = 'outbox:message.created:'.$context->get(Persisted::class)->id,
            'normalize' => $context->replaceCommand(new SendInput($context->command()->space, trim($context->command()->body), $context->command()->clientKey)),
            'unchanged' => $context->markUnchanged(),
            'throw' => throw new RuntimeException('stage refused'),
            'replace-late' => $context->replaceCommand($context->command()),
            'change-space' => $context->replaceCommand(new SendInput('other', $context->command()->body)),
            'open-tx' => self::$db->begin(),
            'network' => self::$db->level('main') > 0 ? throw new RuntimeException('network call inside a transaction') : Log::line('    network: sent'),
            'fail' => throw new RuntimeException('broadcast driver down'),
        };
    }

    private function persist(OperationContext $context): void
    {
        if ($context->command()->body === 'same') {
            $context->markUnchanged();

            return;
        }
        $id = 'm'.(count(self::$db->rows) + 1);
        self::$db->rows[] = 'message:'.$id.':'.$context->command()->body;
        $context->put(new Persisted($id));
    }
}

final class Resolver implements StageResolver
{
    public function make(string $class): object
    {
        return new $class;
    }
}

final class Observer implements OperationObserver
{
    public function completed(OperationContext $context): void
    {
        Log::line("  completed {$context->operation()} {$context->operationId()} changed=".($context->changed() ? 'yes' : 'no'));
    }

    public function afterCommitFailed(OperationContext $context, string $stage, Throwable $exception): void
    {
        Log::line("  reported after-commit failure: {$stage}: {$exception->getMessage()}");
    }
}

/** Receipts keyed by client key; a failed run commits a rolled_back receipt and defers the cause. */
final class FakeReceipts implements ReceiptGate
{
    /** @var array<string, string> */
    public array $receipts = [];

    public function __construct(private FakeDb $db) {}

    public function execute(ReceiptStrategy $policy, OperationContext $context, Closure $work): ReceiptOutcome
    {
        $key = $context->command()->clientKey;

        if ($key === null) {
            $work();

            return ReceiptOutcome::ran();
        }

        if (($this->receipts[$key] ?? null) === 'committed') {
            Log::line("    receipt {$key}: replayed");

            return ReceiptOutcome::replayed();
        }
        $snapshot = $this->db->rows;

        try {
            $work();
        } catch (Throwable $e) {
            $this->db->rows = $snapshot;
            $this->receipts[$key] = 'rolled_back';
            Log::line("    receipt {$key}: rolled_back (work undone to savepoint)");

            return ReceiptOutcome::failed($e);
        }
        $this->receipts[$key] = 'committed';
        Log::line("    receipt {$key}: committed");

        return ReceiptOutcome::ran();
    }
}

final class SendReceipts implements ReceiptStrategy
{
    public function intent(OperationContext $context): ?ReceiptIntent
    {
        return null;
    }

    public function completion(OperationContext $context): ReceiptCompletion
    {
        throw new LogicException('unused by the fake gate');
    }

    public function replay(OperationContext $context, ReceiptResult $result): void {}
}

function stageClass(string $id): string
{
    $class = 'Chatom\\Tests\\Unit\\Operations\\Pipeline\\Support\\Stages\\'.str_replace(['.', '-'], ['__', '_'], $id);

    if (! class_exists($class)) {
        throw new LogicException("No fixture stage [{$id}].");
    }

    return $class;
}

function core(string $id, Phase $phase, Effects $effects = Effects::None): StageDefinition
{
    return StageDefinition::make($id)->in($phase)->effects($effects)->handledBy(stageClass($id));
}

/** @return list<OperationChain> */
function operations(): array
{
    return [new OperationChain('message.send', [
        core('core.resolve-document', Phase::Prepare),
        core('core.authorize-sender', Phase::Authorize),
        core('core.validate-content', Phase::Validate),
        core('core.validate-length', Phase::Validate),
        core('core.parse-mentions', Phase::Validate),
        core('core.content-filters', Phase::Validate),
        core('core.rate-limit', Phase::Validate, Effects::Admission),
        core('core.lock-channel', Phase::Lock, Effects::Db),
        core('core.reauthorize-sender', Phase::Reauthorize),
        core('core.persist-message', Phase::Persist, Effects::Db),
        core('core.persist-mentions', Phase::Project, Effects::Db),
        core('core.attach-nodes', Phase::Project, Effects::Db),
        core('core.record-outbox', Phase::Record, Effects::Db),
        core('core.notify-offline', Phase::AfterCommit, Effects::Dispatch),
        core('core.dispatch-events', Phase::AfterCommit),
    ], SendReceipts::class, ['core.rate-limit'])];
}

/** @return list<StageDefinition> */
function plugins(): array
{
    return [
        StageDefinition::make('attachments.validate')->for('message.send')->in(Phase::Validate)
            ->after(CoreStages::PARSE_MENTIONS)->before(CoreStages::CONTENT_FILTERS)->handledBy(stageClass('attachments.validate')),
        StageDefinition::make('attachments.persist')->for('message.send')->in(Phase::Project)->effects(Effects::Db)
            ->after(CoreStages::PERSIST_MENTIONS)->before(CoreStages::ATTACH_NODES)->requires('attachments')->handledBy(stageClass('attachments.persist')),
        StageDefinition::make('voice-message.probe')->for('message.send')->in(Phase::Validate)->effects(Effects::Admission)
            ->after(CoreStages::VALIDATE_CONTENT)->handledBy(stageClass('voice-message.probe')),
        StageDefinition::make('forum.content-limits')->for('message.send')->in(Phase::Validate)
            ->onlyFor(channelType: 'forum_topic')->handledBy(stageClass('forum.content-limits')),
        StageDefinition::make('app.reject-blank')->for('message.send')->in(Phase::Validate)
            ->onlyFor(space: 'site-a')->handledBy(stageClass('app.reject-blank')),
        StageDefinition::make('broadcasting.message-created')->for('message.send')->in(Phase::AfterCommit)
            ->effects(Effects::Dispatch)->before(CoreStages::NOTIFY_OFFLINE)->handledBy(stageClass('broadcasting.message-created')),
    ];
}

function compile(array $plugins, array $unsafe = []): CompiledPipelines
{
    return (new PipelineCompiler)->compile(operations(), $plugins, ['attachments', 'reactions'], $unsafe);
}

function run(CompiledPipelines $pipelines, FakeDb $db, FakeReceipts $receipts, SendInput $input, string $opId, ?string $channelType = 'messaging', string $space = 'default'): void
{
    $runner = new OperationRunner($pipelines, new Resolver, $db, $receipts, new Observer, new RejectionReasons([]), static fn (Closure $work): mixed => $work());

    try {
        $runner->run(new OperationStart(
            operation: 'message.send',
            operationId: $opId,
            space: SpaceId::from($space),
            connection: 'main',
            actor: ActorRef::of('user', 7),
            origin: ActorKind::Human,
            command: $input,
            channelType: $channelType,
            capabilities: ['attachments'],
        ));
    } catch (Throwable $e) {
        Log::line('  threw '.(new ReflectionClass($e))->getShortName().': '.$e->getMessage());
    }
    Log::line('  rows: '.($db->rows === [] ? '-' : implode(', ', $db->rows)));
}

function scenario(string $title, array $script, Closure $body): void
{
    Log::line('');
    Log::line("## {$title}");
    ScriptedStage::$script = [];
    foreach ($script as $id => $action) {
        ScriptedStage::$script[stageClass($id)] = $action;
    }
    $body();
}

/** @return list<StageDefinition> */
function invalidContributions(): array
{
    return [
        StageDefinition::make('core.validate-content')->for('message.send')->in(Phase::Validate)->handledBy(stageClass('x.y')),
        StageDefinition::make('Bad Id')->for('message.send')->in(Phase::Validate)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.missing-anchor')->for('message.send')->in(Phase::Validate)->after('core.nope')->handledBy(stageClass('x.y')),
        StageDefinition::make('x.cross-phase')->for('message.send')->in(Phase::Validate)->after(CoreStages::PERSIST_MENTIONS)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.network-in-tx')->for('message.send')->in(Phase::Record)->effects(Effects::Dispatch)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.write-outside-tx')->for('message.send')->in(Phase::Validate)->effects(Effects::Db)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.second-persist')->for('message.send')->in(Phase::Persist)->effects(Effects::Db)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.a')->for('message.send')->in(Phase::Project)->after('x.b')->handledBy(stageClass('x.y')),
        StageDefinition::make('x.b')->for('message.send')->in(Phase::Project)->after('x.a')->handledBy(stageClass('x.y')),
        StageDefinition::make('x.dup')->for('message.send')->in(Phase::Validate)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.dup')->for('message.send')->in(Phase::Validate)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.unknown-op')->for('message.teleport')->in(Phase::Validate)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.unknown-cap')->for('message.send')->in(Phase::Validate)->requires('telepathy')->handledBy(stageClass('x.y')),
        StageDefinition::make('x.no-handler')->for('message.send')->in(Phase::Validate),
        StageDefinition::make('x.not-a-stage')->for('message.send')->in(Phase::Validate)->handledBy(SendInput::class),
        StageDefinition::make('x.no-phase')->for('message.send')->handledBy(stageClass('x.y')),
        StageDefinition::make('x.self')->for('message.send')->in(Phase::Validate)->before('x.self')->handledBy(stageClass('x.y')),
        StageDefinition::make('x.no-operation')->in(Phase::Validate)->handledBy(stageClass('x.y')),
        StageDefinition::make('x.after-rate-limit')->for('message.send')->in(Phase::Validate)->after(CoreStages::RATE_LIMIT)->handledBy(stageClass('x.y')),
    ];
}

function initialize(): array
{
    $db = new FakeDb;
    ScriptedStage::$db = $db;
    ScriptedStage::$script = [];
    foreach (['core.resolve-document' => 'normalize', 'core.persist-message' => 'persist', 'core.persist-mentions' => 'project', 'core.record-outbox' => 'outbox', 'broadcasting.message-created' => 'network', 'core.notify-offline' => 'network'] as $id => $action) {
        ScriptedStage::$script[stageClass($id)] = $action;
    }

    return [$db, new FakeReceipts($db)];
}

function trace(Closure $work): string
{
    ob_start();

    try {
        $work();

        return trim(ob_get_contents());
    } finally {
        ob_end_clean();
    }
}

function expectedSection(int $number): string
{
    $text = file_get_contents(__DIR__.'/worked-example.out');
    preg_match('/^#{1,2} '.$number.'\..*?\n(.*?)(?=^#{1,2} \d+\.|\z)/ms', $text, $matches);

    return trim($matches[1]);
}
