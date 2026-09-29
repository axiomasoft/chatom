<?php

declare(strict_types=1);

use Chatom\Operations\Internal\Pipeline\SignalsOperationObserver;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Debug\ExceptionHandler;

it('keeps the failed stage in protected traces and outside metric labels', function (): void {
    $recorder = new RecordingSignalRecorder;
    (new Signals($recorder))->afterCommitFailure('message.send', 'plugin.broadcast');
    expect(SignalName::AfterCommitFail->unit())->toBe('count')
        ->and(SignalName::AfterCommitFail->allowedLabels())->toBe(['operation'])
        ->and($recorder->events()[0])->toBe(['type' => 'count', 'signal' => 'SIG-AFTER-COMMIT-FAIL', 'value' => 1, 'labels' => ['operation' => 'message.send']])
        ->and($recorder->events()[1]['fields'])->toBe(['operation' => 'message.send', 'stage' => 'plugin.broadcast']);
});

it('attempts the failure signal even when the exception reporter throws', function (): void {
    $failure = new RuntimeException('stage failed');
    $reporter = Mockery::mock(ExceptionHandler::class);
    $reporter->shouldReceive('report')->once()->with($failure)->andThrow(new RuntimeException('logger failed'));
    $context = Mockery::mock(OperationContext::class);
    $context->shouldReceive('operation')->once()->andReturn('message.send');
    $recorder = new RecordingSignalRecorder;
    $observer = new SignalsOperationObserver(new Signals($recorder), $reporter);
    expect(fn () => $observer->afterCommitFailed($context, 'plugin.broadcast', $failure))->toThrow(RuntimeException::class, 'logger failed')
        ->and($recorder->events()[0]['signal'])->toBe('SIG-AFTER-COMMIT-FAIL');
});
