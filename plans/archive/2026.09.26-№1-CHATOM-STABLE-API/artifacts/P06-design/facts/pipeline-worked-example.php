<?php

// Worked example of the P06.1 kernel (pure PHP, no Laravel): compiler, determinism, every compile error,
// and the runner's transaction/receipt/after-commit semantics over an in-memory fake database.
// Run from the repository root:
//   php plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P06-design/facts/pipeline-worked-example.php \
//     | diff - plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P06-design/facts/pipeline-worked-example.out
// The fake transaction manager mirrors Laravel 12/13 (research/P06-design-rag.md E1/E2): savepoint rollback
// discards callbacks registered inside it; callbacks run after the outermost commit, or at once with no
// transaction open. Stubs: ErrorCode (P04.3 adds the two cases for real).

declare(strict_types=1);

namespace {
    spl_autoload_register(static function (string $c): void {
        if (! str_starts_with($c, 'Chatom\\')) {
            return;
        }
        $rel = str_replace('\\', '/', substr($c, 7)).'.php';
        foreach ([dirname(__DIR__, 5).'/packages/core/src/', __DIR__.'/../code/packages/core/src/', __DIR__.'/../../P04-design/code/packages/core/src/'] as $root) {
            if (is_file($root.$rel)) {
                require $root.$rel;

                return;
            }
        }
    });
}

namespace Chatom\Errors\Enums {
    enum ErrorCode: string
    {
        case InvalidPipeline = 'invalid_pipeline';
        case PipelineViolation = 'pipeline_violation';

        public function category(): ErrorCategory
        {
            return ErrorCategory::Internal;
        }
    }
}

namespace Example {
    use Chatom\Actors\Data\ActorRef;
    use Chatom\Actors\Enums\ActorKind;
    use Chatom\Operations\Exceptions\InvalidPipelineException;
    use Chatom\Operations\Exceptions\PipelineViolationException;
    use Chatom\Operations\Internal\Pipeline\CompiledPipelines;
    use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
    use Chatom\Operations\Internal\Pipeline\Contracts\OperationObserver;
    use Chatom\Operations\Internal\Contracts\OperationTransactions;
    use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
    use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptPolicy;
    use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
    use Chatom\Operations\Internal\Pipeline\OperationDefinition;
    use Chatom\Operations\Internal\Pipeline\OperationRunner;
    use Chatom\Operations\Internal\Pipeline\OperationStart;
    use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
    use Chatom\Operations\Internal\Pipeline\ReceiptOutcome;
    use Chatom\Operations\Internal\Pipeline\UnsafePipelineOverrides;
    use Chatom\Operations\Pipeline\Effects;
    use Chatom\Operations\Pipeline\OperationContext;
    use Chatom\Operations\Pipeline\Phase;
    use Chatom\Operations\Pipeline\Stage;
    use Chatom\Operations\Pipeline\StageDefinition;
    use Chatom\Spaces\Data\SpaceId;
    use Closure;
    use RuntimeException;
    use Throwable;

    final readonly class SendInput implements OperationCommand
    {
        public function __construct(public ?string $space, public string $body, public ?string $clientKey = null) {}

        public function targetSpace(): ?string
        {
            return $this->space;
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

        public function execute(ReceiptPolicy $policy, OperationContext $context, Closure $work): ReceiptOutcome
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

    final class SendReceipts implements ReceiptPolicy
    {
        public function intent(OperationContext $context): ?\Chatom\Operations\Internal\Data\ReceiptIntent
        {
            return null;
        }

        public function completion(OperationContext $context): \Chatom\Operations\Internal\Data\ReceiptCompletion
        {
            throw new \LogicException('unused by the fake gate');
        }

        public function replay(OperationContext $context, \Chatom\Operations\Internal\Data\ReceiptResult $result): void {}
    }

    function stageClass(string $id): string
    {
        $class = 'Example\\Stages\\'.str_replace(['.', '-'], ['__', '_'], $id);
        if (! class_exists($class)) {
            $short = substr($class, strlen('Example\\Stages\\'));
            eval("namespace Example\\Stages; final class {$short} extends \\Example\\ScriptedStage {}");
        }

        return $class;
    }

    function core(string $id, Phase $phase, Effects $effects = Effects::None): StageDefinition
    {
        return StageDefinition::make($id)->in($phase)->effects($effects)->handledBy(stageClass($id));
    }

    /** @return list<OperationDefinition> */
    function operations(): array
    {
        return [new OperationDefinition('message.send', [
            core('core.resolve-document', Phase::Prepare),
            core('core.authorize-sender', Phase::Authorize),
            core('core.validate-content', Phase::Validate),
            core('core.validate-length', Phase::Validate),
            core('core.parse-mentions', Phase::Validate),
            core('core.content-filters', Phase::Validate),
            core('core.rate-limit', Phase::Validate, Effects::External),
            core('core.lock-channel', Phase::Lock, Effects::Db),
            core('core.reauthorize-sender', Phase::Reauthorize),
            core('core.persist-message', Phase::Persist, Effects::Db),
            core('core.persist-mentions', Phase::Project, Effects::Db),
            core('core.attach-nodes', Phase::Project, Effects::Db),
            core('core.record-outbox', Phase::Record, Effects::Db),
            core('core.notify-offline', Phase::AfterCommit, Effects::External),
            core('core.dispatch-events', Phase::AfterCommit),
        ], SendReceipts::class, ['core.rate-limit'])];
    }

    /** @return list<StageDefinition> */
    function plugins(): array
    {
        return [
            StageDefinition::make('attachments.validate')->for('message.send')->in(Phase::Validate)
                ->after('core.parse-mentions')->before('core.content-filters')->handledBy(stageClass('attachments.validate')),
            StageDefinition::make('attachments.persist')->for('message.send')->in(Phase::Project)->effects(Effects::Db)
                ->after('core.persist-mentions')->before('core.attach-nodes')->requires('attachments')->handledBy(stageClass('attachments.persist')),
            StageDefinition::make('voice-message.probe')->for('message.send')->in(Phase::Validate)->effects(Effects::External)
                ->after('core.validate-content')->handledBy(stageClass('voice-message.probe')),
            StageDefinition::make('forum.content-limits')->for('message.send')->in(Phase::Validate)
                ->onlyFor(channelType: 'forum_topic')->handledBy(stageClass('forum.content-limits')),
            StageDefinition::make('app.reject-blank')->for('message.send')->in(Phase::Validate)
                ->onlyFor(space: 'site-a')->handledBy(stageClass('app.reject-blank')),
            StageDefinition::make('broadcasting.message-created')->for('message.send')->in(Phase::AfterCommit)
                ->effects(Effects::External)->before('core.notify-offline')->handledBy(stageClass('broadcasting.message-created')),
        ];
    }

    function compile(array $plugins, array $unsafe = []): CompiledPipelines
    {
        return (new PipelineCompiler)->compile(operations(), $plugins, ['attachments', 'reactions'], $unsafe);
    }

    function run(CompiledPipelines $pipelines, FakeDb $db, FakeReceipts $receipts, SendInput $input, string $opId, ?string $channelType = 'messaging', string $space = 'default'): void
    {
        $runner = new OperationRunner($pipelines, new Resolver, $db, $receipts, new Observer);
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
            Log::line('  threw '.(new \ReflectionClass($e))->getShortName().': '.$e->getMessage());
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

    $base = ['core.resolve-document' => 'normalize', 'core.persist-message' => 'persist', 'core.persist-mentions' => 'project', 'core.record-outbox' => 'outbox',
        'broadcasting.message-created' => 'network', 'core.notify-offline' => 'network'];

    Log::line('# 1. compiled message.send (contributed stages given in declaration order)');
    $compiled = compile(plugins());
    foreach ($compiled->describe() as $line) {
        Log::line(str_replace('Example\\Stages\\', '', $line));
    }

    Log::line('');
    Log::line('# 2. determinism: reversed and shuffled contribution order give the same pipeline');
    $reversed = compile(array_reverse(plugins()));
    $shuffled = plugins();
    mt_srand(42);
    shuffle($shuffled);
    Log::line('reversed identical: '.($reversed->describe() === $compiled->describe() ? 'yes' : 'NO'));
    Log::line('shuffled identical: '.(compile($shuffled)->describe() === $compiled->describe() ? 'yes' : 'NO'));

    Log::line('');
    Log::line('# 3. every compile error, reported together');
    try {
        compile([
            StageDefinition::make('core.validate-content')->for('message.send')->in(Phase::Validate)->handledBy(stageClass('x.y')),
            StageDefinition::make('Bad Id')->for('message.send')->in(Phase::Validate)->handledBy(stageClass('x.y')),
            StageDefinition::make('x.missing-anchor')->for('message.send')->in(Phase::Validate)->after('core.nope')->handledBy(stageClass('x.y')),
            StageDefinition::make('x.cross-phase')->for('message.send')->in(Phase::Validate)->after('core.persist-mentions')->handledBy(stageClass('x.y')),
            StageDefinition::make('x.network-in-tx')->for('message.send')->in(Phase::Record)->effects(Effects::External)->handledBy(stageClass('x.y')),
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
            StageDefinition::make('x.after-rate-limit')->for('message.send')->in(Phase::Validate)->after('core.rate-limit')->handledBy(stageClass('x.y')),
        ], ['message.send:core.nope' => stageClass('x.y')]);
        Log::line('compiled?!');
    } catch (InvalidPipelineException $e) {
        Log::line('InvalidPipelineException ('.$e->errorCode().', '.count($e->problems()).' problems):');
        foreach ($e->problems() as $problem) {
            Log::line(' - '.$problem);
        }
    }

    $db = new FakeDb;
    ScriptedStage::$db = $db;
    $receipts = new FakeReceipts($db);

    scenario('4. happy path, no client key', $base, function () use ($compiled, $db, $receipts): void {
        run($compiled, $db, $receipts, new SendInput(null, '  hello  '), 'op-4');
    });

    scenario('5. plugin stage throws in validate: nothing written, no side effects', array_replace($base, ['voice-message.probe' => 'throw']), function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        run($compiled, $db, $receipts, new SendInput(null, 'voice'), 'op-5');
    });

    scenario('6. plugin stage throws in project: whole operation rolled back, outbox empty', array_replace($base, ['attachments.persist' => 'throw']), function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        run($compiled, $db, $receipts, new SendInput(null, 'with file'), 'op-6');
    });

    scenario('7. same failure with a client key: receipt rolled_back commits, cause rethrown after commit', array_replace($base, ['attachments.persist' => 'throw']), function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        run($compiled, $db, $receipts, new SendInput(null, 'with file', 'k-7'), 'op-7');
    });

    scenario('8. retry k-7 succeeds, then a retry with the same key replays without side effects', $base, function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        run($compiled, $db, $receipts, new SendInput(null, 'with file', 'k-7'), 'op-8a');
        run($compiled, $db, $receipts, new SendInput(null, 'with file', 'k-7'), 'op-8b');
    });

    scenario('9. after-commit stage fails: operation stays committed, later after-commit stages still run', array_replace($base, ['broadcasting.message-created' => 'fail']), function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        run($compiled, $db, $receipts, new SendInput(null, 'hi'), 'op-9');
    });

    scenario('10. persist marks unchanged: project, record and after-commit skipped', $base, function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        run($compiled, $db, $receipts, new SendInput(null, 'same'), 'op-10');
    });

    scenario('11. conditions: forum stage only for forum_topic, app stage only in space site-a', array_replace($base, ['forum.content-limits' => 'throw', 'app.reject-blank' => 'throw']), function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        run($compiled, $db, $receipts, new SendInput(null, 'chat'), 'op-11a', 'messaging');
        run($compiled, $db, $receipts, new SendInput(null, 'post'), 'op-11b', 'forum_topic');
        run($compiled, $db, $receipts, new SendInput('site-a', 'comment'), 'op-11c', 'messaging', 'site-a');
    });

    scenario('12. violations: late command replacement, target change, open transaction', array_replace($base, ['attachments.persist' => 'replace-late']), function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        run($compiled, $db, $receipts, new SendInput(null, 'late'), 'op-12a');
        ScriptedStage::$script = [stageClass('core.resolve-document') => 'normalize', stageClass('voice-message.probe') => 'change-space'];
        run($compiled, $db, $receipts, new SendInput(null, 'move'), 'op-12b');
        ScriptedStage::$script = [stageClass('core.resolve-document') => 'normalize', stageClass('core.persist-message') => 'persist', stageClass('core.attach-nodes') => 'open-tx'];
        $fresh = new FakeDb;
        ScriptedStage::$db = $fresh;
        run($compiled, $fresh, new FakeReceipts($fresh), new SendInput(null, 'leak'), 'op-12c');
        ScriptedStage::$db = $db;
    });

    scenario('13. caller already in a transaction: after-commit waits for the outer commit; outer rollback discards it', $base, function () use ($compiled, $db, $receipts): void {
        $db->rows = [];
        $db->transaction('main', function () use ($compiled, $db, $receipts): void {
            run($compiled, $db, $receipts, new SendInput(null, 'nested'), 'op-13a');
            Log::line('  (outer transaction still open)');
        });
        try {
            $db->transaction('main', function () use ($compiled, $db, $receipts): void {
                run($compiled, $db, $receipts, new SendInput(null, 'doomed'), 'op-13b');
                throw new RuntimeException('outer failure');
            });
        } catch (RuntimeException $e) {
            Log::line('  outer threw: '.$e->getMessage());
        }
        Log::line('  rows after outer rollback: '.implode(', ', $db->rows));
    });

    scenario('14. unsafe override (tests only) replaces a core handler; cannot target a missing stage', ['core.authorize-sender' => 'pass'], function (): void {
        $overrides = (new UnsafePipelineOverrides)->unsafeReplace('message.send', 'core.authorize-sender', stageClass('test.allow-all'));
        $lines = compile(plugins(), $overrides->replacements())->get('message.send')->describe();
        Log::line('  '.str_replace('Example\\Stages\\', '', $lines[1]));
    });
}
