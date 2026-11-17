<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Operations\Contracts\ReceiptPolicy as PublicReceiptPolicy;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\Pipeline\Contracts\CommittedReceiptCommand;
use Chatom\Operations\Internal\Pipeline\Contracts\CommittedReceiptGate;
use Chatom\Operations\Internal\Pipeline\Contracts\CommittedReceiptStrategy;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationObserver;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\TenantContext;
use Closure;
use LogicException;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Runs one operation through its compiled pipeline:
 *
 *   Prepare → Authorize → Validate            (no transaction; a throw writes nothing)
 *   [transaction] Lock → [receipt] Reauthorize → Persist → Project → Record [/receipt] [/transaction]
 *   AfterCommit                                (after the outermost commit; failures are reported, not thrown)
 *
 * Project and Record are skipped when Persist marked the operation unchanged; AfterCommit is skipped for
 * unchanged and replayed operations, so a retry with the same client key has no second side effect.
 */
#[Internal]
final readonly class OperationRunner
{
    private const array BEFORE_TRANSACTION = [Phase::Prepare, Phase::Authorize, Phase::Validate];

    public function __construct(
        private CompiledPipelines $pipelines,
        private StageResolver $resolver,
        private OperationTransactions $transactions,
        private ?ReceiptGate $receipts,
        private OperationObserver $observer,
        private RejectionReasons $reasons,
        /** @var Closure(Closure(): mixed): mixed runs Reauthorize in a decision frame: every seat read is locked and current (SenderAuthorization::deciding) */
        private Closure $currentReads,
        private ?OperationHandles $handles = null,
        /** @var (Closure(RunningOperation): void)|null */
        private ?Closure $complete = null,
        private ?TenantContext $tenants = null,
    ) {}

    public function run(OperationStart $start): RunningOperation
    {
        $pipeline = $this->pipelines->get($start->operation);
        $operation = new RunningOperation($start, $this->tenants?->current()?->value);

        $work = fn (): RunningOperation => $this->runOperation($pipeline, $operation);

        return $this->handles instanceof OperationHandles ? $this->handles->dispatch($work) : $work();
    }

    private function runOperation(CompiledPipeline $pipeline, RunningOperation $operation): RunningOperation
    {

        foreach (self::BEFORE_TRANSACTION as $phase) {
            $this->runPhase($pipeline, $phase, $operation);
        }

        $policy = $pipeline->receipts === null ? null : $this->resolver->make($pipeline->receipts);

        if ($policy instanceof PublicReceiptPolicy) {
            $policy = new PluginReceiptStrategy($policy);
        }

        $command = $operation->command();
        $committedOnly = $command instanceof CommittedReceiptCommand && $command->requiresCommittedReceipt();

        if ($committedOnly && (! $policy instanceof CommittedReceiptStrategy || ! $this->receipts instanceof CommittedReceiptGate)) {
            throw ReceiptIntentException::forMessage('A committed receipt replay requires a supported receipt gate and strategy.');
        }

        $outcome = $this->transactions->transaction(
            $operation->connection(),
            function () use ($pipeline, $operation, $policy, $committedOnly): ReceiptOutcome {
                $execute = function () use ($pipeline, $operation, $policy, $committedOnly): ReceiptOutcome {
                    $this->runPhase($pipeline, Phase::Lock, $operation);
                    // Before the receipt claim: a refusal rolls back the whole transaction and leaves no receipt row, as an
                    // Authorize refusal does. A replay is admitted against the current state either way: its seat reads lock
                    // the row, as committed now, never an older snapshot of a transaction the host opened before.
                    ($this->currentReads)(fn () => $this->runPhase($pipeline, Phase::Reauthorize, $operation));
                    $work = function () use ($pipeline, $operation, $committedOnly): void {
                        if ($committedOnly) {
                            throw ReceiptIntentException::forMessage('Committed receipt replay cannot run domain work.');
                        }
                        $this->runPhase($pipeline, Phase::Persist, $operation);

                        if ($operation->changed()) {
                            $this->runPhase($pipeline, Phase::Project, $operation);
                            ($this->complete ?? static fn (): null => null)($operation);
                            $this->runPhase($pipeline, Phase::Record, $operation);

                            if ($operation->has(OutboxIntents::class)
                                && ! array_any($pipeline->phase(Phase::Record), static fn (CompiledStage $stage): bool => $stage->handler === RecordOutboxIntents::class)) {
                                // Typed core transitions may be invoked by a plugin owner. Core still owns its ledger.
                                $this->executeStage(new CompiledStage('core.record-outbox', Phase::Record, RecordOutboxIntents::class, Effects::Db, null, [], [], true), $operation, $pipeline);
                            }
                        }
                    };

                    if ($policy === null) {
                        $work();

                        return ReceiptOutcome::ran();
                    }

                    $outcome = ($this->receipts ?? throw new LogicException('No receipt gate is installed.'))->execute($policy, $operation, $work);

                    if ($committedOnly && ($outcome->ran || ! $operation->has(ReceiptVerdict::class) || $operation->get(ReceiptVerdict::class)->ranNow)) {
                        throw ReceiptIntentException::forMessage('Committed receipt replay did not produce a replay verdict.');
                    }

                    return $outcome;
                };

                return $this->handles instanceof OperationHandles ? $this->handles->run($operation, $execute) : $execute();
            },
        );

        $operation->finish();

        if ($outcome->deferred instanceof Throwable) {
            throw $outcome->deferred;
        }

        if ($outcome->ran && $operation->changed()) {
            $this->transactions->afterCommitOnConnection(
                $operation->connection(),
                fn () => $this->afterCommit($pipeline, $operation),
            );
        }

        try {
            $this->observer->completed($operation);
        } catch (Throwable) {
            // Optional telemetry must not change the result of a committed operation.
        }

        return $operation;
    }

    private function runPhase(CompiledPipeline $pipeline, Phase $phase, RunningOperation $operation): void
    {
        foreach ($pipeline->phase($phase) as $stage) {
            if (! $this->applies($stage, $operation)) {
                continue;
            }

            $this->executeStage($stage, $operation, $pipeline);
        }
    }

    private function afterCommit(CompiledPipeline $pipeline, RunningOperation $operation): void
    {
        $work = fn () => $this->afterCommitStages($pipeline, $operation);
        $this->handles instanceof OperationHandles ? $this->handles->dispatch($work) : $work();
    }

    private function afterCommitStages(CompiledPipeline $pipeline, RunningOperation $operation): void
    {
        foreach ($pipeline->phase(Phase::AfterCommit) as $stage) {
            if (! $this->applies($stage, $operation)) {
                continue;
            }

            try {
                $this->executeStage($stage, $operation, $pipeline);
            } catch (Throwable $exception) {
                try {
                    $this->observer->afterCommitFailed($operation, $stage->id, $exception);
                } catch (Throwable) {
                    // Reporting failures cannot interrupt the remaining after-commit stages.
                }
            }
        }
    }

    private function executeStage(CompiledStage $stage, RunningOperation $operation, CompiledPipeline $pipeline): void
    {
        // A plugin operation's command has no identity contract core can check: only its own plugin may normalize it.
        $operation->enter($stage->phase, $stage->id, mayReplace: $pipeline->owner === null || $stage->owner === $pipeline->owner, owner: $stage->owner);
        $connection = $operation->connection();
        $level = $this->transactions->level($connection);

        try {
            if ($stage->phase->transactional()) {
                $this->handles?->assertLive($operation);
            }
            $this->stage($stage)->handle($operation);
            $after = $this->transactions->level($connection);

            if ($after !== $level) {
                throw $operation->violation("left the transaction level at {$after}, expected {$level}");
            }

            $operation->assertIdentityIntact();

            if ($stage->phase->transactional()) {
                $this->handles?->assertLive($operation);
            }
        } catch (Throwable $exception) {
            if ($this->transactions->level($connection) > $level) {
                $this->transactions->rollBackTo($connection, $level);
            }

            // A reason no enabled plugin owns is the stage author's error, not a rejection the caller can act on.
            $problem = $exception instanceof MessageRejectedException ? $this->reasons->problem($exception->reason()) : null;

            throw $problem === null ? $exception : $operation->violation($problem);
        } finally {
            $operation->leave();
        }
    }

    private function applies(CompiledStage $stage, RunningOperation $operation): bool
    {
        if ($stage->spaces !== [] && ! in_array($operation->space()->value, $stage->spaces, true)) {
            return false;
        }

        if ($stage->channelTypes !== [] && ! in_array($operation->channelType(), $stage->channelTypes, true)) {
            return false;
        }

        return $stage->requires === null || in_array($stage->requires, $operation->capabilities(), true);
    }

    private function stage(CompiledStage $stage): Stage
    {
        return $this->resolver->make($stage->handler);
    }
}
