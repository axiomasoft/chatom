<?php

declare(strict_types=1);

namespace Chatom\Services\Webhooks;

use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Models\Webhooks\OutboxMessage;
use Chatom\Support\Config;
use Illuminate\Support\Str;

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
    public function dispatch(WebhookEvent $event, array $payload, ?string $panel = null): void
    {
        $eventId = $this->eventId(event: $event, payload: $payload);

        /** @var class-string<OutboxMessage> $outboxClass */
        $outboxClass = Config::model('outbox');

        if ($outboxClass::query()->where('event_id', $eventId)->exists()) {
            return;
        }

        $outboxClass::query()->create([
            'event_id' => $eventId,
            'panel' => $panel ?? 'default',
            'topic' => $payload['channel_id'] ?? null,
            'event' => $event->value,
            'payload' => $payload,
            'available_at' => now(),
            'status' => 'pending',
            'attempts' => 0,
        ]);
    }

    /**
     * Sign a serialized payload with HMAC-SHA256 for the X-Chatom-Signature
     * header the relay sends. The endpoint verifies it with its signing_secret.
     */
    public function sign(string $payload, string $secret): string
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
    private function eventId(WebhookEvent $event, array $payload): string
    {
        $supplied = $payload['event_id'] ?? null;

        if (is_string($supplied) && $supplied !== '') {
            return $supplied;
        }

        return (string) Str::uuid7();
    }
}
