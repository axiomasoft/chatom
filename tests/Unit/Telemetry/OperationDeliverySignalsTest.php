<?php

declare(strict_types=1);

use Chatom\Actors\Enums\ActorKind;
use Chatom\Operations\Internal\Pipeline\ReceiptVerdict;
use Chatom\Operations\Internal\Pipeline\SignalsOperationObserver;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Outbox\Internal\Console\OutboxCommand;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
use Chatom\Telemetry\Signals;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\NamespaceNotFoundException;

it('keeps stable operation and delivery fields and bounds metric labels', function (): void {
    $recorder = new RecordingSignalRecorder;
    $signals = new Signals($recorder);
    $signals->operation(
        id: 'op-1',
        correlation: 'corr-1',
        space: 'default',
        operation: 'message.send',
        plugin: 'core',
        actorKind: 'user',
        phase: 'record',
        outcome: 'created',
        duration: 12,
        retry: 1,
        receipt: 'created',
        protected: ['tenant' => 'tenant-a', 'user' => 'user-a', 'message' => 'message-a'],
    );
    $signals->deliveryState(
        event: 'event-1',
        deliveryId: 'delivery-1',
        consumer: 'core.broadcast',
        destinationKey: 'endpoint-secret',
        attempt: 2,
        status: 'dead',
        lease: 'expired',
        latency: 40,
        errorCode: 'DELIVERY_HANDLER_EXCEPTION',
        protected: ['tenant' => 'tenant-a'],
    );

    expect(SignalName::Operation->allowedLabels())->toBe(['operation', 'plugin', 'actor_kind', 'phase', 'outcome'])
        ->and(SignalName::DeliveryState->allowedLabels())->toBe(['consumer', 'status', 'lease', 'error_code'])
        ->and($recorder->events()[0]['labels'])->toBe([
            'operation' => 'message.send',
            'plugin' => 'core',
            'actor_kind' => 'human',
            'phase' => 'record',
            'outcome' => 'created',
        ])
        ->and(array_keys($recorder->events()[1]['fields']))->toBe([
            'id', 'correlation', 'space', 'plugin', 'actor_kind', 'phase', 'outcome', 'duration', 'retry', 'receipt', 'tenant', 'user', 'message',
        ])
        ->and($recorder->events()[1]['fields']['tenant'])->toBe('tenant-a')
        ->and($recorder->events()[1]['fields']['user'])->toBe('user-a')
        ->and($recorder->events()[1]['fields']['message'])->toBe('message-a')
        ->and($recorder->events()[2]['labels'])->toBe([
            'consumer' => 'core.broadcast',
            'status' => 'dead',
            'lease' => 'expired',
            'error_code' => 'handler_exception',
        ])
        ->and($recorder->events()[3]['fields']['destination_hash'])->toBe(hash('sha256', 'endpoint-secret'))
        ->and($recorder->events()[3]['fields'])->not->toHaveKey('destination_key')
        ->and(json_encode($recorder->events()[0]['labels']))->not->toContain('tenant-a')
        ->and(json_encode($recorder->events()[2]['labels']))->not->toContain('tenant-a');
    ConformanceProofControl::verify('tests/Unit/Telemetry/OperationDeliverySignalsTest.php::keeps stable operation and delivery fields and bounds metric labels', 'telemetry-stable-fields/v1', ['events' => $recorder->events(), 'outcome' => 'accepted', 'diagnostic' => '']);
});

it('metric labels reject tenant user and message ids', function (): void {
    $secret = '01932a7e-7b4a-7c3d-8e4f-0123456789ab';
    $recorder = new RecordingSignalRecorder;
    (new Signals($recorder))->operation(
        id: 'op-2',
        correlation: 'corr-2',
        space: 'default',
        operation: $secret,
        plugin: $secret,
        actorKind: $secret,
        phase: $secret,
        outcome: $secret,
        duration: -5,
        retry: -1,
        receipt: 'sk_live_receipt',
        protected: [
            'tenant' => 'tenant-kept',
            'user' => 'user-kept',
            'message' => 'message-kept',
            'body' => 'private body text',
            'secret' => 'sk_live_secret',
            'private_body' => 'hidden body',
            'lease_token' => 'lease-token-value',
        ],
    );
    (new Signals($recorder))->deliveryState(
        event: 'event-2',
        deliveryId: 'delivery-2',
        consumer: $secret,
        destinationKey: 'endpoint-secret',
        attempt: 1,
        status: $secret,
        lease: $secret,
        latency: -3,
        errorCode: $secret,
        protected: ['message' => 'message-kept', 'body' => 'private body text'],
    );
    $labels = json_encode([$recorder->events()[0]['labels'], $recorder->events()[2]['labels']]);
    $trace = json_encode([$recorder->events()[1]['fields'], $recorder->events()[3]['fields']]);

    expect($labels)->not->toContain($secret)
        ->and($labels)->not->toContain('tenant-kept')
        ->and($labels)->not->toContain('user-kept')
        ->and($labels)->not->toContain('message-kept')
        ->and($labels)->not->toContain('private body text')
        ->and($labels)->not->toContain('sk_live')
        ->and($recorder->events()[0]['labels']['plugin'])->toBe('other')
        ->and($recorder->events()[0]['labels']['actor_kind'])->toBe('other')
        ->and($recorder->events()[0]['labels']['phase'])->toBe('other')
        ->and($recorder->events()[0]['labels']['outcome'])->toBe('rejected')
        ->and($recorder->events()[0]['labels']['operation'])->toBe('other')
        ->and($recorder->events()[1]['fields']['duration'])->toBe(0)
        ->and($recorder->events()[1]['fields']['retry'])->toBe(0)
        ->and($recorder->events()[1]['fields']['tenant'])->toBe('tenant-kept')
        ->and($recorder->events()[1]['fields']['body'])->toBe('[redacted]')
        ->and($recorder->events()[1]['fields']['secret'])->toBe('[redacted]')
        ->and($recorder->events()[1]['fields']['private_body'])->toBe('[redacted]')
        ->and($recorder->events()[1]['fields']['lease_token'])->toBe('[redacted]')
        ->and($recorder->events()[1]['fields']['receipt'])->toBe('[redacted]')
        ->and($recorder->events()[2]['labels']['consumer'])->toBe('other')
        ->and($recorder->events()[2]['labels']['status'])->toBe('other')
        ->and($recorder->events()[2]['labels']['error_code'])->toBe('other')
        ->and($recorder->events()[3]['fields']['latency'])->toBe(0)
        ->and($trace)->not->toContain('endpoint-secret')
        ->and($trace)->not->toContain('private body text')
        ->and($trace)->toContain('message-kept');
    $secretInLabels = str_contains($labels, $secret);
    ConformanceProofControl::verify('tests/Unit/Telemetry/OperationDeliverySignalsTest.php::metric labels reject tenant user and message ids', 'telemetry-signal-labels/v1', [
        'operation_labels' => $recorder->events()[0]['labels'], 'operation_fields' => $recorder->events()[1]['fields'],
        'delivery_labels' => $recorder->events()[2]['labels'], 'delivery_fields' => $recorder->events()[3]['fields'],
        'outcome' => $secretInLabels ? 'accepted' : 'rejected', 'diagnostic' => $labels,
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('redacts operation and delivery fields before calling a host recorder', function (): void {
    $traces = [];
    $recorder = Mockery::mock(SignalRecorder::class);
    $recorder->shouldReceive('count')->twice();
    $recorder->shouldReceive('trace')->twice()->andReturnUsing(function (string $name, array $fields) use (&$traces): void {
        $traces[$name] = $fields;
    });
    $signals = new Signals($recorder);
    $protected = ['tenant' => 'tenant-kept', 'body' => 'private body', 'secret' => 'private secret', 'lease_token' => 'private token'];
    $signals->operation('op', 'corr', 'default', 'message.send', 'core', 'human', 'record', 'created', 1, 0, 'sk_private_receipt', $protected);
    $signals->deliveryState('event', 'delivery', 'core.push.fanout', 'private-destination', 1, 'dead', 'none', 1, 'DELIVERY_HANDLER_EXCEPTION', $protected);

    foreach ($traces as $fields) {
        expect($fields['tenant'])->toBe('tenant-kept')
            ->and($fields['body'])->toBe('[redacted]')
            ->and($fields['secret'])->toBe('[redacted]')
            ->and($fields['lease_token'])->toBe('[redacted]');
    }
    expect($traces['SIG-OPERATION']['receipt'])->toBe('[redacted]')
        ->and(json_encode($traces))->not->toContain('private body', 'private secret', 'private token', 'private-destination', 'sk_private_receipt');
});

it('exposes one outbox command family', function (): void {
    $signature = (new ReflectionProperty(OutboxCommand::class, 'signature'))->getDefaultValue();

    expect($signature)->toContain('chatom:outbox')
        ->and($signature)->toContain('--space')
        ->and($signature)->toContain('--consumer')
        ->and($signature)->toContain('--status')
        ->and($signature)->toContain('--limit')
        ->and($signature)->toContain('--json')
        ->and($signature)->toContain('--id')
        ->and($signature)->toContain('--apply')
        ->and($signature)->not->toContain('chatom:outbox:status')
        ->and($signature)->not->toContain('chatom:outbox:redrive');
    ConformanceProofControl::verify('tests/Unit/Telemetry/OperationDeliverySignalsTest.php::exposes one outbox command family', 'outbox-command-signature/v1', ['signature' => $signature, 'outcome' => 'accepted', 'diagnostic' => '']);
});

it('does not register a separate outbox status alias', function (): void {
    $root = dirname(__DIR__, 3);
    $provider = (string) file_get_contents($root.'/packages/core/src/ChatomServiceProvider.php');
    $runtime = (string) file_get_contents($root.'/packages/core/src/Laravel/Registrars/ChatomRuntimeRegistrar.php');
    $console = (string) file_get_contents($root.'/packages/core/src/Outbox/Internal/Console/OutboxCommand.php');

    expect($provider)->toContain('ChatomRuntimeRegistrar::class')
        ->and($runtime)->toContain('OutboxCommand::class')
        ->and($console)->toContain("'chatom:outbox")
        ->and($console)->not->toContain('chatom:outbox:status')
        ->and($console)->not->toContain('chatom:outbox:redrive');
    $registersCommand = str_contains($runtime, 'OutboxCommand::class');
    $statusAlias = str_contains($console, 'chatom:outbox:status');
    $redriveAlias = str_contains($console, 'chatom:outbox:redrive');
    $application = new Application;
    $application->addCommand(new OutboxCommand);
    $rejections = [];
    foreach (['chatom:outbox:status', 'chatom:outbox:redrive'] as $alias) {
        expect(ConformanceProofControl::observeException(fn () => $application->find($alias), $rejections, $alias))
            ->toThrow(NamespaceNotFoundException::class, 'chatom:outbox');
    }
    ConformanceProofControl::verify('tests/Unit/Telemetry/OperationDeliverySignalsTest.php::does not register a separate outbox status alias', 'outbox-command-family/v1', [
        'provider_registers_outbox_command' => $registersCommand, 'console_declares_status_alias' => $statusAlias, 'console_declares_redrive_alias' => $redriveAlias,
        'alias_rejections' => $rejections,
        'outcome' => $statusAlias || $redriveAlias || in_array(null, $rejections, true) ? 'accepted' : 'rejected',
        'diagnostic' => implode("\n", array_unique(array_column($rejections, 'message'))),
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('records an operation signal when a pipeline completes', function (): void {
    $context = Mockery::mock(OperationContext::class);
    $context->shouldReceive('operationId')->andReturn('op-1');
    $context->shouldReceive('operation')->andReturn('message.send');
    $context->shouldReceive('space')->andReturn(SpaceId::from('default'));
    $context->shouldReceive('origin')->andReturn(ActorKind::Human);
    $context->shouldReceive('phase')->andReturn(Phase::Record);
    $context->shouldReceive('changed')->andReturn(true);
    $context->shouldReceive('has')->with(ReceiptVerdict::class)->andReturn(false);
    $recorder = new RecordingSignalRecorder;
    (new SignalsOperationObserver(new Signals($recorder), Mockery::mock(ExceptionHandler::class)))->completed($context);

    expect($recorder->events()[0]['name'])->toBe('SIG-CORR')
        ->and($recorder->events()[1]['signal'])->toBe('SIG-OPERATION')
        ->and($recorder->events()[1]['labels']['actor_kind'])->toBe('human')
        ->and($recorder->events()[1]['labels']['phase'])->toBe('record')
        ->and($recorder->events()[2]['fields']['duration'])->toBe(0)
        ->and(json_encode($recorder->events()[1]['labels']))->not->toContain('op-1');
});
