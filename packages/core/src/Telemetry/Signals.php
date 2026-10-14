<?php

declare(strict_types=1);

namespace Chatom\Telemetry;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Repair\Contracts\Projection;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;

/**
 * Thin helper around the optional recorder. Callers never pass deny labels.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class Signals
{
    public function __construct(
        private SignalRecorder $recorder,
    ) {}

    public function sendOutcome(string $operation, string $outcome): void
    {
        $this->recorder->count(
            SignalName::SendOutcome,
            1,
            [
                'operation' => $operation,
                'outcome' => $outcome,
            ],
        );
    }

    public function afterCommitFailure(string $operation, string $stage): void
    {
        $this->recorder->count(SignalName::AfterCommitFail, 1, ['operation' => $operation]);
        $this->recorder->trace(SignalName::AfterCommitFail->value, ['operation' => $operation, 'stage' => $stage]);
    }

    public function delivery(string $status, ?string $failureClass = null): void
    {
        $labels = ['outcome' => $status];

        if (is_string($failureClass) && $failureClass !== '') {
            $labels['failure_class'] = $failureClass;
        }

        $this->recorder->count(SignalName::DeliveryOutcome, 1, $labels);

        if ($status === 'dead') {
            $this->recorder->count(SignalName::Dlq, 1, $labels);
        }
    }

    public function recoveryFail(string $outcome): void
    {
        $this->recorder->count(
            SignalName::RecoveryFail,
            1,
            ['outcome' => $outcome],
        );
    }

    public function corr(string $operationId, string $operation): void
    {
        $this->recorder->trace('SIG-CORR', [
            'correlation_id' => $operationId,
            'operation' => $operation,
        ]);
    }

    public function outboxAge(float $seconds, int $due): void
    {
        $this->recorder->gauge(
            SignalName::OutboxAge,
            $seconds,
            ['outcome' => 'ok'],
        );
        $this->recorder->count(
            SignalName::OutboxAge,
            $due,
            ['outcome' => 'ok'],
        );
    }

    public function drift(Projection $projection): void
    {
        $this->recorder->count(
            SignalName::ProjDrift,
            1,
            ['projection' => $projection->value],
        );
    }
}
