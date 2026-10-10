<?php

declare(strict_types=1);

use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\Services\LabelGuard;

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

it('accepts PRJ-* projection codes and drops row ids', function (): void {
    expect(LabelGuard::metric(SignalName::ProjDrift, [
        'projection' => 'PRJ-MEMBER-COUNT',
        'channel_id' => 'ch-9',
    ]))->toBe([
        'projection' => 'PRJ-MEMBER-COUNT',
    ]);
});

it('drops a projection label no installed rebuilder owns', function (): void {
    expect(LabelGuard::metric(SignalName::ProjDrift, ['projection' => 'PRJ-FORUM-VOTE']))->toBe([])
        ->and(LabelGuard::metric(SignalName::ProjDrift, ['projection' => 'PRJ-NOPE']))->toBe([]);
});
