<?php

declare(strict_types=1);

namespace Chatom\Services\Webhooks;

use Chatom\Jobs\DeliverWebhook;
use Chatom\Models\Webhooks\OutboxMessage;
use Chatom\Models\Webhooks\WebhookDelivery;
use Chatom\Models\Webhooks\WebhookEndpoint;
use Chatom\Support\Config;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * The transactional-outbox RELAY: the reliable webhook fan-out half (F10).
 *
 * Realtime vs webhooks — two separate channels with different guarantees:
 *   - Realtime broadcast is handled by the BroadcastMessage pipe (Unit 9a),
 *     fired after-commit for low latency, best-effort, NOT replayed.
 *   - Webhook delivery is handled HERE: durable, at-least-once, with retry /
 *     backoff / dead-letter / signed POST. This relay never touches realtime.
 *
 * process() drains pending outbox rows (status='pending', available_at <= now),
 * expands each into one WebhookDelivery per subscribed active endpoint, and
 * dispatches a DeliverWebhook job per delivery. The outbox row is then marked
 * 'dispatched'. Idempotency is row-state driven: only 'pending' rows are read
 * and the read+flip runs under a row lock inside a transaction, so a second
 * concurrent or repeated process() never fans the same event out twice.
 */
final class OutboxRelay
{
    /**
     * Drain up to $limit pending outbox rows into per-endpoint webhook
     * deliveries and dispatch their delivery jobs. Returns the number of outbox
     * rows processed (whether or not any endpoint was subscribed).
     */
    public function process(int $limit = 100): int
    {
        $messages = $this->claimPending(limit: $limit);

        foreach ($messages as $message) {
            $this->fanOut(message: $message);
        }

        return $messages->count();
    }

    /**
     * Atomically read and flip a batch of pending outbox rows to 'dispatched'
     * under a row lock, so the same row is never relayed by two workers. Outside
     * a real transactional store the lock degrades gracefully; the status flip
     * still guarantees a given row is fanned out once per process() call.
     *
     * @return Collection<int, OutboxMessage>
     */
    private function claimPending(int $limit): Collection
    {
        /** @var class-string<OutboxMessage> $outboxClass */
        $outboxClass = Config::model('outbox');

        return DB::transaction(function () use ($outboxClass, $limit) {
            /** @var Collection<int, OutboxMessage> $messages */
            $messages = $outboxClass::query()
                ->where('status', 'pending')
                ->where('available_at', '<=', now())
                ->orderBy('available_at')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            $messages->each(static function (OutboxMessage $message): void {
                $message->forceFill([
                    'status' => 'dispatched',
                    'dispatched_at' => now(),
                ])->save();
            });

            return $messages;
        });
    }

    /**
     * Create a pending WebhookDelivery for every active endpoint subscribed to
     * the outbox row's event and dispatch its delivery job.
     */
    private function fanOut(OutboxMessage $message): void
    {
        foreach ($this->subscribedEndpoints(event: $message->event) as $endpoint) {
            $delivery = $this->createDelivery(message: $message, endpoint: $endpoint);

            Bus::dispatch(new DeliverWebhook(deliveryId: (string) $delivery->getKey()));
        }
    }

    /**
     * The active endpoints whose subscription list contains this event. The
     * events column is a JSON array, so subscription is matched in PHP to stay
     * portable across the supported drivers.
     *
     * @return Collection<int, WebhookEndpoint>
     */
    private function subscribedEndpoints(string $event): Collection
    {
        /** @var class-string<WebhookEndpoint> $endpointClass */
        $endpointClass = Config::model('webhook_endpoint');

        return $endpointClass::query()
            ->where('is_active', true)
            ->get()
            ->filter(static fn (WebhookEndpoint $endpoint): bool => in_array($event, $endpoint->events, true))
            ->values();
    }

    private function createDelivery(OutboxMessage $message, WebhookEndpoint $endpoint): WebhookDelivery
    {
        /** @var class-string<WebhookDelivery> $deliveryClass */
        $deliveryClass = Config::model('webhook_delivery');

        return $deliveryClass::query()->create([
            'endpoint_id' => $endpoint->getKey(),
            'event' => $message->event,
            'payload' => $message->payload,
            'status' => 'pending',
            'attempts' => 0,
            'next_retry_at' => now(),
        ]);
    }
}
