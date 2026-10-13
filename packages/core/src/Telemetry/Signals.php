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
            signal: SignalName::SendOutcome,
            value: 1,
            labels: [
                'operation' => $operation,
                'outcome' => $outcome,
            ],
        );
    }

    public function afterCommitFailure(string $operation, string $stage): void
    {
        $this->recorder->count(signal: SignalName::AfterCommitFail, value: 1, labels: ['operation' => $operation]);
        $this->recorder->trace(SignalName::AfterCommitFail->value, ['operation' => $operation, 'stage' => $stage]);
    }

    public function delivery(string $status, ?string $failureClass = null): void
    {
        $labels = ['outcome' => $status];

        if (is_string($failureClass) && $failureClass !== '') {
            $labels['failure_class'] = $failureClass;
        }

        $this->recorder->count(signal: SignalName::DeliveryOutcome, value: 1, labels: $labels);

        if ($status === 'dead') {
            $this->recorder->count(signal: SignalName::Dlq, value: 1, labels: $labels);
        }
    }

    public function recoveryFail(string $outcome): void
    {
        $this->recorder->count(
            signal: SignalName::RecoveryFail,
            value: 1,
            labels: ['outcome' => $outcome],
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
            signal: SignalName::OutboxAge,
            value: $seconds,
            labels: ['outcome' => 'ok'],
        );
        $this->recorder->count(
            signal: SignalName::OutboxAge,
            value: $due,
            labels: ['outcome' => 'ok'],
        );
    }

    public function drift(Projection $projection): void
    {
        $this->recorder->count(
            signal: SignalName::ProjDrift,
            value: 1,
            labels: ['projection' => $projection->value],
        );
    }
}
