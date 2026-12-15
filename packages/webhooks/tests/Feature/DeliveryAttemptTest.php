<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function attemptDelivery(): WebhookDelivery
{
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/a',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
    ]);

    return WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'message.created:lease',
        'destination_revision' => $endpoint->getKey().':1',
        'payload' => ['message_id' => 'm-1'],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ]);
}

it('rejects a stale token and keeps the newer lease', function (): void {
    $delivery = attemptDelivery();
    $attempts = app(WebhookDeliveryAttempt::class);
    $first = $attempts->claim(delivery: $delivery);
    $delivery->refresh();
    $delivery->forceFill([
        'status' => 'pending',
        'lease_token' => null,
        'lease_expires_at' => null,
    ])->save();
    $second = $attempts->claim(delivery: $delivery->refresh());

    expect($first)->not->toBeNull()
        ->and($second)->not->toBeNull()
        ->and($attempts->ackSuccess(delivery: $delivery->refresh(), token: (string) $first))->toBeFalse()
        ->and($delivery->refresh()->status)->toBe('leased')
        ->and($attempts->ackSuccess(delivery: $delivery->refresh(), token: (string) $second))->toBeTrue()
        ->and($delivery->refresh()->status)->toBe('delivered');
});

it('reports an expired last attempt exactly once when moving it to the dead-letter queue', function (): void {
    $delivery = attemptDelivery();
    $policy = app(WebhookDeliveryPolicy::class);
    $signals = new class implements SignalRecorder
    {
        /** @var list<array{signal: SignalName, value: int, labels: array<string, string>}> */
        public array $counts = [];

        public function count(SignalName $signal, int $value, array $labels = []): void
        {
            $this->counts[] = ['signal' => $signal, 'value' => $value, 'labels' => $labels];
        }

        public function gauge(SignalName $signal, float $value, array $labels = []): void {}

        public function trace(string $name, array $fields = []): void {}
    };
    $attempts = new WebhookDeliveryAttempt($signals, $policy);
    $delivery->forceFill(['attempts' => $policy->maxAttempts - 1])->save();
    $token = $attempts->claim($delivery);

    expect($token)->not->toBeNull()
        ->and($attempts->claim($delivery))->toBeNull()
        ->and($delivery->refresh()->status)->toBe('leased')
        ->and($signals->counts)->toBe([]);

    $delivery->forceFill(['lease_expires_at' => now()->subSecond()])->save();

    expect($attempts->claim($delivery))->toBeNull()
        ->and($delivery->refresh()->status)->toBe('dead')
        ->and($delivery->attempts)->toBe($policy->maxAttempts)
        ->and($delivery->lease_token)->toBeNull()
        ->and($delivery->next_retry_at)->toBeNull()
        ->and($attempts->claim($delivery))->toBeNull()
        ->and($attempts->ackSuccess($delivery, (string) $token))->toBeFalse()
        ->and($signals->counts)->toBe([
            ['signal' => SignalName::DeliveryOutcome, 'value' => 1, 'labels' => ['outcome' => 'dead']],
            ['signal' => SignalName::Dlq, 'value' => 1, 'labels' => ['outcome' => 'dead']],
        ]);
});

it('uses the committed attempt count when a read replica lags behind the last claim', function (): void {
    $delivery = attemptDelivery();
    $policy = app(WebhookDeliveryPolicy::class);
    $attempts = app(WebhookDeliveryAttempt::class);
    $delivery->forceFill(['attempts' => $policy->maxAttempts - 1])->save();
    $token = $attempts->claim($delivery);
    expect($token)->toBeString();

    // Keep the real delivery on the writer and expose its pre-claim count on the reader.
    if ($delivery->getConnection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The simulated reader uses a separate in-memory SQLite database.');
    }
    $name = 'webhook_replica_lag';
    DB::build(['name' => $name, 'driver' => 'sqlite', 'database' => ':memory:']);

    try {
        $split = DB::connection($name);
        $split->getSchemaBuilder()->create($delivery->getTable(), static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->integer('attempts');
        });
        $split->table($delivery->getTable())->insert(['id' => $delivery->getKey(), 'attempts' => $policy->maxAttempts - 1]);
        $split->setReadPdo($split->getPdo());
        $split->setPdo($delivery->getConnection()->getPdo());
        $delivery->setConnection($name);

        expect($delivery->newQuery()->whereKey($delivery->getKey())->value('attempts'))->toBe($policy->maxAttempts - 1)
            ->and($attempts->ackFailure($delivery, (string) $token, 'http', 'HTTP 503'))->toBeTrue()
            ->and($delivery->refresh()->status)->toBe('dead')
            ->and($delivery->next_retry_at)->toBeNull();
    } finally {
        DB::purge($name);
    }
});

it('fails early when the lease does not outlive the HTTP timeout', function (): void {
    ChatomConfig::set('chatom-webhooks.timeout', 10);
    ChatomConfig::set('chatom-webhooks.lease_seconds', 10);

    expect(fn () => app(WebhookDeliveryPolicy::class)->leaseSeconds)->toThrow(InvalidConfigurationException::class);
});

it('reclaims an expired lease and refuses a retry before its due time', function (): void {
    $delivery = attemptDelivery();
    $attempts = app(WebhookDeliveryAttempt::class);
    $first = $attempts->claim(delivery: $delivery);

    expect($first)->not->toBeNull()
        ->and($attempts->claim(delivery: $delivery->refresh()))->toBeNull();

    $delivery->forceFill(['lease_expires_at' => now()->subSecond()])->save();
    $second = $attempts->claim(delivery: $delivery->refresh());

    expect($second)->not->toBeNull()
        ->and($second)->not->toBe($first)
        ->and($attempts->ackSuccess(delivery: $delivery, token: (string) $first))->toBeFalse();

    expect($attempts->ackFailure(delivery: $delivery->refresh(), token: (string) $second, failureClass: 'http', error: 'HTTP 503'))->toBeTrue()
        ->and($delivery->refresh()->status)->toBe('retryable')
        ->and($attempts->claim(delivery: $delivery))->toBeNull();
});
