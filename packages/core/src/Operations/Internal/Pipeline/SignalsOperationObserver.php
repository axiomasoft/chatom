<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Internal\Pipeline\Contracts\OperationObserver;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Throwable;

final readonly class SignalsOperationObserver implements OperationObserver
{
    public function __construct(
        private Signals $signals,
        private ExceptionHandler $exceptions,
    ) {}

    public function completed(OperationContext $context): void
    {
        $this->signals->corr(operationId: $context->operationId(), operation: $context->operation());
        $outcome = $context->changed() ? 'created' : 'unchanged';
        $receipt = $outcome;

        if ($context->has(ReceiptVerdict::class)) {
            $verdict = $context->get(ReceiptVerdict::class);
            $receipt = $verdict->code->value;
            $outcome = $verdict->ranNow ? $receipt : 'replayed';
        }
        $this->signals->operation(
            id: $context->operationId(),
            correlation: $context->operationId(),
            space: $context->space()->value,
            operation: $context->operation(),
            plugin: 'core',
            actorKind: $context->origin()->value,
            phase: $context->phase()->value,
            outcome: $outcome,
            duration: $context instanceof RunningOperation ? $context->durationMilliseconds() : 0,
            retry: 0,
            receipt: $receipt,
        );
    }

    public function afterCommitFailed(OperationContext $context, string $stage, Throwable $exception): void
    {
        try {
            $this->exceptions->report($exception);
        } finally {
            $this->signals->afterCommitFailure(operation: $context->operation(), stage: $stage);
        }
    }
}
