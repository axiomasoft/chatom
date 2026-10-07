<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Stages domain events for webhook (and realtime) fan-out by writing a row to
 * the transactional outbox (F7/F10). This is the SYNCHRONOUS half: it only
 * durably records the event in the same DB so the write is atomic with the
 * message that triggered it. The actual HTTP delivery (retries, backoff, DLQ,
 * signed POST) is the outbox relay's job — Unit 10. Idempotent by event_id:
 * a re-dispatch of the same event is a no-op.
 *
 * Thin side-effect service (read/store-only): it persists an outbox row and
 * signs payloads. It makes no business decisions and never accepts a Request.
 */
final class WebhookDispatcher
{
    /**
     * Record an event in the outbox for later delivery. Returns silently if a row
     * for this event already exists (idempotency by event_id), so a retried send
     * never stages a duplicate.
     *
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(OutboxEvent $event, array $payload, ?string $space = null): FanoutOutcome
    {
        $eventId = $this->eventId(event: $event, payload: $payload);
        $spaceId = SpaceId::from($space ?? 'default');
        $resolved = resolve(SpaceDefinitions::class)->get($spaceId);
        $topic = isset($payload['channel_id']) ? StoredValue::string($payload['channel_id']) : null;

        $result = resolve(OutboxWriter::class)->stage(
            space: $resolved,
            event: $event->value,
            eventId: $eventId,
            payload: $payload,
            topic: $topic,
        );
        $ids = resolve(SpaceTransactions::class)->connection($spaceId)->table($resolved->table('webhook_deliveries'))
            ->where('event_id', $eventId)->pluck('id')->map(static fn (mixed $id): string => StoredValue::string($id))->values()->all();

        return new FanoutOutcome(
            eventId: $eventId, status: $result->status, eligibleCount: count($ids),
            replayed: $result->replayed, deliveryIds: $result->replayed ? [] : array_values($ids),
        );
    }

    /**
     * Sign a serialized payload with HMAC-SHA256 for internal legacy callers.
     * Delivery signatures are produced by WebhookSignature.
     */
    public function sign(string $payload, #[SensitiveParameter] string $secret): string
    {
        return hash_hmac(algo: 'sha256', data: $payload, key: $secret);
    }

    /**
     * A stable event id for idempotency: prefer the caller-supplied id in the
     * payload, otherwise a fresh uuid7 (so unkeyed events still stage exactly
     * one row each).
     *
     * @param  array<string, mixed>  $payload
     */
    private function eventId(OutboxEvent $event, array $payload): string
    {
        $supplied = $payload['event_id'] ?? null;

        if (is_string($supplied) && $supplied !== '') {
            return $supplied;
        }

        return (string) Str::uuid7();
    }
}
