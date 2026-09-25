<?php

declare(strict_types=1);

use Chatom\Enums\Telemetry\SignalName;
use Chatom\Telemetry\LabelGuard;

it('keeps only closed metric labels and coerces unknown operations to other', function (): void {
    $labels = LabelGuard::metric(SignalName::SendOutcome, [
        'operation' => 'mystery.op',
        'outcome' => 'created',
        'channel_id' => 'ch-1',
        'actor_id' => 'user-1',
        'fingerprint' => 'abc',
        'correlation_id' => 'corr-1',
    ]);

    expect($labels)->toBe([
        'operation' => 'other',
        'outcome' => 'created',
    ]);
});

it('omits unknown delivery failure classes and never labels SIG-CORR', function (): void {
    expect(LabelGuard::metric(SignalName::DeliveryAttempt, [
        'outcome' => 'suppressed',
        'failure_class' => 'endpoint_disabled',
        'url' => 'https://evil.test',
    ]))->toBe([
        'outcome' => 'suppressed',
        'failure_class' => 'endpoint_disabled',
    ])->and(LabelGuard::metric(SignalName::DeliveryAttempt, [
        'outcome' => 'retryable',
        'failure_class' => 'HTTP 503 from https://hooks.test',
    ]))->toBe([
        'outcome' => 'retryable',
    ])->and(LabelGuard::metric(SignalName::Corr, [
        'correlation_id' => 'abc',
        'operation' => 'message.send',
    ]))->toBe([]);
});

it('accepts PRJ-* projection codes and drops row ids', function (): void {
    expect(LabelGuard::metric(SignalName::ProjDrift, [
        'projection' => 'PRJ-MEMBER-COUNT',
        'channel_id' => 'ch-9',
    ]))->toBe([
        'projection' => 'PRJ-MEMBER-COUNT',
    ]);
});
