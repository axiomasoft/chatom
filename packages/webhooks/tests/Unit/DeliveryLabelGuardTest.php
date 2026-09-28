<?php

declare(strict_types=1);

use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\Services\LabelGuard;

it('omits unknown delivery failure classes and never labels SIG-CORR', function (): void {
    expect(LabelGuard::metric(SignalName::DeliveryOutcome, [
        'outcome' => 'suppressed',
        'failure_class' => 'endpoint_disabled',
        'url' => 'https://evil.test',
    ]))->toBe([
        'outcome' => 'suppressed',
        'failure_class' => 'endpoint_disabled',
    ])->and(LabelGuard::metric(SignalName::DeliveryOutcome, [
        'outcome' => 'retryable',
        'failure_class' => 'HTTP 503 from https://hooks.test',
    ]))->toBe([
        'outcome' => 'retryable',
    ])->and(LabelGuard::metric(SignalName::Corr, [
        'correlation_id' => 'abc',
        'operation' => 'message.send',
    ]))->toBe([]);
});
