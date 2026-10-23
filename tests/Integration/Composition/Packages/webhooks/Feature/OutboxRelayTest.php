<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Outbox\Internal\OutboxRelay;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Drives the transactional-outbox RELAY half end-to-end on the default
 * space against the real SQLite schema: OutboxRelay::process() fans pending
 * outbox rows out into per-endpoint WebhookDelivery rows and DeliverWebhook jobs,
 * the chatom:relay / chatom:prune commands tick and reclaim it, and — crucially —
 * the relay NEVER touches the realtime broadcast channel (no double broadcast).
 *
 * Jobs are faked (Queue::fake / Bus::fake) so dispatch is asserted without running
 * the HTTP job; the relay's idempotency is row-state driven (pending -> dispatched).
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

function relayOutbox(array $attributes = []): OutboxMessage
{
    return OutboxMessage::query()->create(array_merge([
        'event_id' => 'evt-'.Str::uuid7(),
        'space' => 'default',
        'topic' => '298a664f-356e-310d-baf9-117a0d108b1e',
        'event' => 'message.created',
        'payload' => ['message_id' => 'm-1', 'channel_id' => '298a664f-356e-310d-baf9-117a0d108b1e'],
        'available_at' => now(),
        'status' => 'pending',
        'attempts' => 0,
    ], $attributes));
}

function relayEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create(array_merge([
        'space' => 'default',
        'url' => 'https://hooks.test/receive',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'failure_count' => 0,
    ], $attributes));
}

function relay(): OutboxRelay
{
    return app(OutboxRelay::class);
}

// ---------------------------------------------------------------------------
// process() — fan-out to a subscribed active endpoint
// ---------------------------------------------------------------------------

it('fans a pending outbox row out to a subscribed active endpoint and dispatches its job', function (): void {
    Queue::fake();

    $endpoint = relayEndpoint();
    $message = relayOutbox();

    $processed = relay()->process();

    expect($processed)->toBe(1);

    // One pending delivery on the subscribed endpoint.
    $deliveries = WebhookDelivery::query()->get();

    expect($deliveries)->toHaveCount(1)
        ->and((string) $deliveries->first()->endpoint_id)->toBe((string) $endpoint->getKey())
        ->and($deliveries->first()->event)->toBe('message.created')
        ->and($deliveries->first()->status)->toBe('pending')
        ->and($deliveries->first()->attempts)->toBe(0)
        ->and($deliveries->first()->payload['message_id'])->toBe('m-1');

    // The outbox row is flipped to dispatched and stamped.
    $message->refresh();

    expect($message->status)->toBe('fanned')
        ->and($message->dispatched_at)->toBeInstanceOf(Carbon::class);

    // A DeliverWebhook job is queued for the created delivery.
    Queue::assertPushed(DeliverWebhook::class, 1);
});

it('is idempotent: a second process() does not re-fan an already-dispatched row', function (): void {
    Queue::fake();

    relayEndpoint();
    relayOutbox();

    $first = relay()->process();
    $second = relay()->process();

    expect($first)->toBe(1)
        // The second tick sees no pending rows: nothing to relay.
        ->and($second)->toBe(0)
        // Still exactly one delivery and one job — no duplication.
        ->and(WebhookDelivery::query()->count())->toBe(1);

    Queue::assertPushed(DeliverWebhook::class, 1);
});

it('does not create a delivery for an endpoint not subscribed to the event', function (): void {
    Queue::fake();

    relayEndpoint(['events' => ['channel.created']]);
    relayOutbox(['event' => 'message.created']);

    $processed = relay()->process();

    expect($processed)->toBe(1)
        ->and(WebhookDelivery::query()->count())->toBe(0);

    Queue::assertNothingPushed();
});

it('does not create a delivery for an inactive endpoint', function (): void {
    Queue::fake();

    relayEndpoint(['is_active' => false]);
    relayOutbox();

    $processed = relay()->process();

    expect($processed)->toBe(1)
        ->and(WebhookDelivery::query()->count())->toBe(0);

    Queue::assertNothingPushed();
});

it('fans out to every subscribed active endpoint and skips the unsubscribed/inactive ones', function (): void {
    Queue::fake();

    $subscribedA = relayEndpoint(['url' => 'https://a.test/hook']);
    $subscribedB = relayEndpoint(['url' => 'https://b.test/hook', 'events' => ['message.created', 'channel.created']]);
    relayEndpoint(['url' => 'https://c.test/hook', 'events' => ['channel.created']]); // unsubscribed
    relayEndpoint(['url' => 'https://d.test/hook', 'is_active' => false]);             // inactive

    relayOutbox(['event' => 'message.created']);

    relay()->process();

    $endpointIds = WebhookDelivery::query()->pluck('endpoint_id')->map(fn ($id): string => (string) $id);

    expect(WebhookDelivery::query()->count())->toBe(2)
        ->and($endpointIds)->toContain((string) $subscribedA->getKey())
        ->and($endpointIds)->toContain((string) $subscribedB->getKey());

    Queue::assertPushed(DeliverWebhook::class, 2);
});

it('counts a processed row even when no endpoint is subscribed', function (): void {
    Queue::fake();

    // No endpoints at all.
    relayOutbox();

    expect(relay()->process())->toBe(1)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

it('leaves a not-yet-available outbox row pending', function (): void {
    Queue::fake();

    relayEndpoint();
    relayOutbox(['available_at' => now()->addHour()]);

    expect(relay()->process())->toBe(0)
        ->and(OutboxMessage::query()->where('status', 'pending')->count())->toBe(1)
        ->and(WebhookDelivery::query()->count())->toBe(0);

    Queue::assertNothingPushed();
});

// ---------------------------------------------------------------------------
// chatom:relay (core) drains pending outbox; chatom:webhooks:retry re-dispatches due retries
// ---------------------------------------------------------------------------

it('chatom:relay drains a pending outbox row into a delivery and a job', function (): void {
    Bus::fake();

    relayEndpoint();
    $message = relayOutbox();

    $this->artisan('chatom:relay')
        ->assertSuccessful();

    expect($message->refresh()->status)->toBe('fanned')
        ->and(WebhookDelivery::query()->where('status', 'pending')->count())->toBe(1);

    Bus::assertDispatched(DeliverWebhook::class, 1);
});

it('chatom:webhooks:retry re-dispatches a due failed retry but skips a not-yet-due one', function (): void {
    Bus::fake();

    $endpoint = relayEndpoint();

    // A failed delivery whose backoff window has elapsed (due now).
    $due = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'payload' => ['message_id' => 'm-due'],
        'status' => 'failed',
        'attempts' => 1,
        'next_retry_at' => now()->subMinute(),
    ]);

    // A failed delivery still inside its backoff window (not due).
    WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'payload' => ['message_id' => 'm-future'],
        'status' => 'failed',
        'attempts' => 1,
        'next_retry_at' => now()->addHour(),
    ]);

    $this->artisan('chatom:webhooks:retry')
        ->assertSuccessful();

    // Only the due retry is re-dispatched.
    Bus::assertDispatched(DeliverWebhook::class, function (DeliverWebhook $job) use ($due): bool {
        return (new ReflectionProperty($job, 'deliveryId'))->getValue($job) === (string) $due->getKey();
    });
    Bus::assertDispatched(DeliverWebhook::class, 1);
});

it('chatom:webhooks:retry honours the --limit option for due deliveries', function (): void {
    Bus::fake();
    $endpoint = relayEndpoint();
    $deliveries = [];

    foreach (range(1, 3) as $index) {
        $deliveries[] = WebhookDelivery::query()->create([
            'endpoint_id' => $endpoint->getKey(),
            'event' => 'message.created',
            'payload' => ['message_id' => 'limited-'.$index],
            'status' => 'failed',
            'attempts' => 1,
            'next_retry_at' => now()->subMinutes($index),
        ]);
    }

    $this->artisan('chatom:webhooks:retry', ['--limit' => 1])->assertSuccessful();

    Bus::assertDispatched(DeliverWebhook::class, 1);
    $dispatchedIds = Bus::dispatched(DeliverWebhook::class)
        ->map(static fn (DeliverWebhook $job): string => (new ReflectionProperty($job, 'deliveryId'))->getValue($job))
        ->all();
    $eligibleIds = array_map(static fn (WebhookDelivery $delivery): string => (string) $delivery->getKey(), $deliveries);

    expect($dispatchedIds)->toHaveCount(1)
        ->and(array_diff($dispatchedIds, $eligibleIds))->toBe([])
        ->and(array_diff($eligibleIds, $dispatchedIds))->toHaveCount(2)
        ->and(WebhookDelivery::query()->whereIn('id', array_diff($eligibleIds, $dispatchedIds))->where('status', 'failed')->count())->toBe(2);
});

it('chatom:webhooks:retry wakes an expired lease left by a crashed worker', function (): void {
    Bus::fake();
    $endpoint = relayEndpoint();
    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'payload' => ['message_id' => 'm-crashed'],
        'status' => 'leased',
        'attempts' => 0,
        'lease_token' => 'abandoned',
        'lease_expires_at' => now()->subSecond(),
        'next_retry_at' => now()->addHour(),
    ]);

    $this->artisan('chatom:webhooks:retry')->assertSuccessful();

    Bus::assertDispatched(DeliverWebhook::class, function (DeliverWebhook $job) use ($delivery): bool {
        return (new ReflectionProperty($job, 'deliveryId'))->getValue($job) === (string) $delivery->getKey();
    });
});

it('chatom:webhooks:retry does not re-dispatch terminal deliveries', function (): void {
    Bus::fake();

    $endpoint = relayEndpoint();

    // Terminal rows with an elapsed (but irrelevant) next_retry_at must be skipped.
    WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'payload' => [],
        'status' => 'delivered',
        'attempts' => 1,
        'next_retry_at' => now()->subMinute(),
    ]);
    WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'payload' => [],
        'status' => 'dead',
        'attempts' => 5,
        'next_retry_at' => now()->subMinute(),
    ]);

    $this->artisan('chatom:webhooks:retry')
        ->assertSuccessful();

    Bus::assertNotDispatched(DeliverWebhook::class);
});

it('chatom:relay honours the --limit option', function (): void {
    Bus::fake();

    relayEndpoint();
    relayOutbox(['event_id' => 'a', 'available_at' => now()->subSeconds(2)]);
    relayOutbox(['event_id' => 'b', 'available_at' => now()->subSecond()]);

    $this->artisan('chatom:relay', ['--limit' => 1])
        ->assertSuccessful();

    // Only one of the two pending rows is drained this tick.
    expect(OutboxMessage::query()->where('status', 'pending')->count())->toBe(1)
        ->and(OutboxMessage::query()->where('status', 'fanned')->count())->toBe(1);

    Bus::assertDispatched(DeliverWebhook::class, 1);
});

// ---------------------------------------------------------------------------
// chatom:prune — reclaim settled history past the retention window
// ---------------------------------------------------------------------------

it('chatom:prune deletes settled outbox rows and terminal deliveries past retention but keeps fresh/pending', function (): void {
    ChatomConfig::set('chatom-webhooks.retention_days', 30);

    $endpoint = relayEndpoint();

    // Stamp created_at well past the retention window for the "old" rows.
    $old = now()->subDays(40);
    $fresh = now()->subDays(1);

    $oldDispatched = relayOutbox(['event_id' => 'old-dispatched', 'status' => 'dispatched']);
    $oldDispatched->forceFill(['created_at' => $old])->save();

    $oldPending = relayOutbox(['event_id' => 'old-pending', 'status' => 'pending']);
    $oldPending->forceFill(['created_at' => $old])->save();

    $freshDispatched = relayOutbox(['event_id' => 'fresh-dispatched', 'status' => 'dispatched']);
    $freshDispatched->forceFill(['created_at' => $fresh])->save();

    $oldDelivered = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created', 'payload' => [], 'status' => 'delivered', 'attempts' => 1,
    ]);
    $oldDelivered->forceFill(['created_at' => $old])->save();

    $oldDead = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created', 'payload' => [], 'status' => 'dead', 'attempts' => 5,
    ]);
    $oldDead->forceFill(['created_at' => $old])->save();

    $oldPendingDelivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created', 'payload' => [], 'status' => 'pending', 'attempts' => 0,
    ]);
    $oldPendingDelivery->forceFill(['created_at' => $old])->save();

    $freshDelivered = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created', 'payload' => [], 'status' => 'delivered', 'attempts' => 1,
    ]);
    $freshDelivered->forceFill(['created_at' => $fresh])->save();

    $this->artisan('chatom:prune')
        ->assertSuccessful();

    // Pruned: old dispatched outbox + old terminal deliveries.
    expect(OutboxMessage::query()->whereKey($oldDispatched->getKey())->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->whereKey($oldDelivered->getKey())->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->whereKey($oldDead->getKey())->exists())->toBeFalse();

    // Kept: old-but-pending outbox, fresh dispatched outbox, old pending delivery,
    // fresh delivered delivery.
    expect(OutboxMessage::query()->whereKey($oldPending->getKey())->exists())->toBeTrue()
        ->and(OutboxMessage::query()->whereKey($freshDispatched->getKey())->exists())->toBeTrue()
        ->and(WebhookDelivery::query()->whereKey($oldPendingDelivery->getKey())->exists())->toBeTrue()
        ->and(WebhookDelivery::query()->whereKey($freshDelivered->getKey())->exists())->toBeTrue();
});

it('prunes settled and fanned outbox rows past retention', function (): void {
    $old = now()->subDays(40);
    $fresh = now()->subDay();

    $settled = relayOutbox(['event_id' => 'old-settled', 'status' => 'settled']);
    $settled->forceFill(['created_at' => $old])->save();
    $fanned = relayOutbox(['event_id' => 'old-fanned', 'status' => 'fanned']);
    $fanned->forceFill(['created_at' => $old])->save();
    $pending = relayOutbox(['event_id' => 'old-pending-check', 'status' => 'pending']);
    $pending->forceFill(['created_at' => $old])->save();
    $recent = relayOutbox(['event_id' => 'recent-fanned', 'status' => 'fanned']);
    $recent->forceFill(['created_at' => $fresh])->save();

    $this->artisan('chatom:prune', ['--days' => 30])->assertSuccessful();

    expect(OutboxMessage::query()->whereKey($settled->getKey())->exists())->toBeFalse()
        ->and(OutboxMessage::query()->whereKey($fanned->getKey())->exists())->toBeFalse()
        ->and(OutboxMessage::query()->whereKey($pending->getKey())->exists())->toBeTrue()
        ->and(OutboxMessage::query()->whereKey($recent->getKey())->exists())->toBeTrue();
});

it('chatom:prune honours the --days override', function (): void {
    $endpoint = relayEndpoint();

    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created', 'payload' => [], 'status' => 'delivered', 'attempts' => 1,
    ]);
    $delivery->forceFill(['created_at' => now()->subDays(5)])->save();

    // With a 10-day window the 5-day-old row survives...
    $this->artisan('chatom:prune', ['--days' => 10])->assertSuccessful();
    expect(WebhookDelivery::query()->whereKey($delivery->getKey())->exists())->toBeTrue();

    // ...with a 1-day window it is reclaimed.
    $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful();
    expect(WebhookDelivery::query()->whereKey($delivery->getKey())->exists())->toBeFalse();
});

it('chatom:prune respects retention measured via Carbon::setTestNow', function (): void {
    ChatomConfig::set('chatom-webhooks.retention_days', 30);

    $endpoint = relayEndpoint();

    // Create a delivered delivery "now"...
    Carbon::setTestNow('2026-01-01 00:00:00');

    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created', 'payload' => [], 'status' => 'delivered', 'attempts' => 1,
    ]);

    // ...then advance time past the retention window and prune.
    Carbon::setTestNow('2026-03-01 00:00:00');

    $this->artisan('chatom:prune')->assertSuccessful();

    expect(WebhookDelivery::query()->whereKey($delivery->getKey())->exists())->toBeFalse();

    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Realtime is NOT duplicated by the relay (no double broadcast)
// ---------------------------------------------------------------------------

it('does not broadcast during relay: the broadcast driver is never touched', function (): void {
    Queue::fake();

    // A spy broadcast driver that records every fan-out call. The relay is the
    // reliable webhook channel and MUST NOT re-broadcast realtime events — that is
    // the BroadcastMessage pipe's job (fired once, after commit, on send).
    $spy = new class implements BroadcastDriver
    {
        /** @var array<int, array{channel: string, event: string}> */
        public array $calls = [];

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->calls[] = ['channel' => $channelId, 'event' => $event];
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void
        {
            $this->calls[] = ['channel' => (string) $actor, 'event' => $event];
        }

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->calls[] = ['channel' => $channelId, 'event' => $event];
        }
    };

    ChatomConfig::set('chatom.drivers.broadcast', 'spy');
    DriverTesting::register(app(), 'broadcast', 'spy', static fn (): BroadcastDriver => $spy);

    relayEndpoint();
    relayOutbox();

    relay()->process();

    // The relay fanned the webhook out (delivery exists) yet never broadcast.
    expect(WebhookDelivery::query()->count())->toBe(1)
        ->and($spy->calls)->toBe([]);
});

it('chatom:relay does not broadcast: no double broadcast on the reliable channel', function (): void {
    Bus::fake();

    $spy = new class implements BroadcastDriver
    {
        /** @var array<int, mixed> */
        public array $calls = [];

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->calls[] = $event;
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void
        {
            $this->calls[] = $event;
        }

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->calls[] = $event;
        }
    };

    ChatomConfig::set('chatom.drivers.broadcast', 'spy');
    DriverTesting::register(app(), 'broadcast', 'spy', static fn (): BroadcastDriver => $spy);

    relayEndpoint();
    relayOutbox();

    $this->artisan('chatom:relay')->assertSuccessful();

    expect($spy->calls)->toBe([]);
});
