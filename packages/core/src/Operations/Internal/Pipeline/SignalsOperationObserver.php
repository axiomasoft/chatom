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
