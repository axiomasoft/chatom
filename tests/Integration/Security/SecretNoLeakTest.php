<?php

declare(strict_types=1);

use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Internal\Services\RecordingAuditRecorder;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
use Chatom\Telemetry\Internal\Services\Redactor;
use Chatom\Tests\Support\Security\CanaryScanner;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class)->group('security');

it('scans logs, failures, queued jobs, audits, telemetry, exports and operator output', function (string $scenario): void {
    $canary = 'whsec_'.base64_encode(random_bytes(32));
    $scanner = new CanaryScanner($canary);
    $audits = new RecordingAuditRecorder;
    $signals = new RecordingSignalRecorder;
    app()->instance(IdempotentAuditSink::class, $audits);
    app()->instance(SignalRecorder::class, $signals);
    $logs = [];
    Log::listen(function ($event) use (&$logs): void {
        $logs[] = $event->message.var_export($event->context, true);
    });
    Queue::fake();
    ChatomConfig::set('chatom-webhooks.max_attempts', 1);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'denied.test' ? ['127.0.0.1'] : ['93.184.216.34'];
        }
    });
    $audience = app(EndpointAudience::class);
    $endpoint = $audience->create('https://hooks.test/hook', ['message.created'], $canary, DeliveryScope::Storage);
    $audience->rotateSecret($endpoint, $canary);
    $secret = app(WebhookSecretStore::class)->current(SpaceId::from('default'), WebhookEndpointId::from((string) $endpoint->getKey()));
    foreach ([$endpoint->toJson(), var_export($endpoint->toArray(), true), (string) $secret,
        json_encode($secret), var_export($secret, true), print_r($secret, true)] as $surface) {
        $scanner->assertNoCanary($surface);
    }

    $captured = [];
    $prior = ini_set('zend.exception_ignore_args', '0');

    try {
        try {
            serialize($secret);
        } catch (LogicException $exception) {
            $captured[] = $exception;
        }

        if ($scenario === 'store-failure') {
            app()->instance(WebhookSecretStore::class, new class implements WebhookSecretStore
            {
                public function current(SpaceId $space, WebhookEndpointId $endpoint): Secret
                {
                    throw new RuntimeException('store_unavailable');
                }

                public function previous(SpaceId $space, WebhookEndpointId $endpoint, DateTimeImmutable $at): ?Secret
                {
                    return null;
                }

                public function rotate(SpaceId $space, WebhookEndpointId $endpoint, #[SensitiveParameter] Secret $next, DateTimeImmutable $graceUntil): int
                {
                    throw new RuntimeException('store_unavailable');
                }
            });
        }
        Http::fake(function () use ($scenario, &$captured) {
            if ($scenario === 'timeout') {
                $exception = new ConnectionException('timeout');
                $captured[] = $exception;

                throw $exception;
            }

            return match ($scenario) {
                'redirect' => Http::response('', 302, ['Location' => 'https://denied.test/hop']),
                'failure' => Http::response('', 500),
                default => Http::response('', 200),
            };
        });

        if ($scenario === 'egress-deny') {
            $endpoint->forceFill(['url' => 'https://denied.test/hook'])->save();
        }
        $delivery = WebhookDelivery::query()->create([
            'endpoint_id' => $endpoint->getKey(), 'event' => 'message.created', 'event_id' => 'canary-event',
            'destination_revision' => $endpoint->getKey().':'.$endpoint->revision,
            'payload' => [], 'status' => 'pending', 'attempts' => 0, 'next_retry_at' => now(),
        ]);
        Artisan::call('chatom:webhooks:retry');
        expect(Queue::pushedJobs())->not->toBeEmpty();
        foreach (Queue::pushedJobs() as $jobs) {
            foreach ($jobs as $job) {
                $scanner->assertNoCanary(serialize($job['job']));
            }
        }
        (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));
        foreach ($captured as $exception) {
            $scanner->assertNoCanary($exception->getMessage().$exception->getTraceAsString());
            // Scan production arguments through the caller boundary. The test harness
            // itself owns the canary and must not be mistaken for a product leak.
            foreach ($exception->getTrace() as $frame) {
                $scanner->assertNoCanary(@var_export($frame['args'] ?? [], true));

                if (($frame['file'] ?? '') === __FILE__) {
                    break;
                }
            }
        }
        expect($delivery->refresh()->status)->toBe(match ($scenario) {
            'failure', 'timeout', 'store-failure' => 'dead',
            'redirect', 'egress-deny' => 'suppressed',
            default => 'delivered',
        });
        $scanner->assertNoCanary(implode('\n', $logs));
        $scanner->assertNoCanary($delivery->toJson());
        $scanner->assertNoCanary(var_export($audits->recorded(), true));
        $scanner->assertNoCanary(json_encode($signals->events(), JSON_THROW_ON_ERROR));
        Artisan::call('chatom:doctor');
        $scanner->assertNoCanary(Artisan::output());
        // Redrive is dry-run by default; it has no --dry-run option.
        Artisan::call('chatom:webhooks:redrive', ['--identity' => ['canary-event|'.$delivery->destination_revision]]);
        $scanner->assertNoCanary(Artisan::output());

        foreach (['list' => ['--json' => true], 'show' => ['endpoint' => (string) $endpoint->getKey(), '--json' => true]] as $name => $arguments) {
            Artisan::call("chatom:webhooks:{$name}", $arguments);
            $scanner->assertNoCanary(Artisan::output());
        }
    } finally {
        ini_set('zend.exception_ignore_args', $prior);
    }
})->with(['deliver', 'redirect', 'failure', 'timeout', 'egress-deny', 'store-failure']);

it('redacts whsec_ canaries and case-insensitive Bearer or Basic credentials from arbitrary telemetry fields', function (): void {
    $canary = 'whsec_'.base64_encode(random_bytes(32));
    $scanner = new CanaryScanner($canary);

    $redacted = Redactor::fields([
        'diagnostic' => $canary,
        'context' => "signing failed with {$canary}",
        'auth_lower' => 'bearer secret-token-123',
        'auth_basic' => 'Basic c2VjcmV0OnBhc3M=',
        'auth_basic_lower' => '  basic c2VjcmV0OnBhc3M=',
    ]);

    $encoded = json_encode($redacted, JSON_THROW_ON_ERROR);
    $scanner->assertNoCanary($encoded);

    expect($redacted['diagnostic'])->toBe('[redacted]')
        ->and($redacted['context'])->toBe('[redacted]')
        ->and($redacted['auth_lower'])->toBe('[redacted]')
        ->and($redacted['auth_basic'])->toBe('[redacted]')
        ->and($redacted['auth_basic_lower'])->toBe('[redacted]')
        ->and($encoded)->not->toContain('secret-token-123')
        ->and($encoded)->not->toContain('c2VjcmV0OnBhc3M=');
});
