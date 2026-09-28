<?php

declare(strict_types=1);

namespace Chatom\Outbox;

use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Data\OutboxStageResult;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Illuminate\Support\Str;
use RuntimeException;

/** Stages and consumes events atomically on the panel connection. */
final readonly class OutboxWriter implements OutboundEventSink
{
    public function __construct(private PanelRegistry $panels) {}

    /** @param array<string, mixed> $payload */
    public function dispatch(OutboxEvent $event, array $payload, ?string $panel = null): void
    {
        $eventId = is_string($payload['event_id'] ?? null) && $payload['event_id'] !== ''
            ? $payload['event_id'] : (string) Str::uuid7();
        $topic = isset($payload['channel_id']) ? (string) $payload['channel_id'] : null;
        $this->stage($this->panels->get($panel ?? 'default'), $event->value, $eventId, $payload, $topic);
    }

    /** @param array<string, mixed> $payload */
    public function stage(Panel $panel, string $event, string $eventId, array $payload, ?string $topic = null): OutboxStageResult
    {
        $connection = PanelTransaction::connection($panel);
        $run = fn (): OutboxStageResult => $this->expand($panel, $event, $eventId, $payload, $topic);

        return $connection->transactionLevel() === 0 ? $connection->transaction($run) : $run();
    }

    /** @param array<string, mixed> $row */
    public function completeLocked(Panel $panel, array $row): OutboxStageResult
    {
        $stored = $row['payload'] ?? [];
        $payload = is_string($stored) ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : $stored;

        return $this->expand(
            $panel, (string) $row['event'], (string) $row['event_id'],
            is_array($payload) ? $payload : [], isset($row['topic']) ? (string) $row['topic'] : null,
        );
    }

    /** @param array<string, mixed> $payload */
    private function expand(Panel $panel, string $event, string $eventId, array $payload, ?string $topic): OutboxStageResult
    {
        $connection = PanelTransaction::connection($panel);
        $table = $panel->table('outbox');
        // Laravel's insertOrIgnore uses ON CONFLICT DO NOTHING on PostgreSQL;
        // a duplicate does not poison the enclosing domain transaction.
        $connection->table($table)->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'event_id' => $eventId,
            'panel' => $panel->getId(),
            'topic' => $topic,
            'event' => $event,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'available_at' => now(),
            'status' => 'open',
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $row = $connection->table($table)->where('event_id', $eventId)->lockForUpdate()->first();

        if ($row === null) {
            throw new RuntimeException('Outbox intent was not recorded.');
        }

        if (! in_array((string) $row->status, ['open', 'pending'], true)) {
            return new OutboxStageResult($eventId, (string) $row->status, true, []);
        }
        $stored = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
        $record = new OutboxRecord($eventId, (string) $row->event, is_array($stored) ? $stored : [], $row->topic === null ? null : (string) $row->topic);
        $worked = [];

        foreach (LegacyRegistration::outboxConsumers(app()) as $consumer) {
            if ($consumer->consume($panel, $record)) {
                $worked[] = $consumer->key();
            }
        }
        $status = $worked === [] ? 'settled' : 'fanned';
        $connection->table($table)->where('event_id', $eventId)->update([
            'status' => $status, 'dispatched_at' => now(), 'updated_at' => now(),
        ]);

        return new OutboxStageResult($eventId, $status, false, $worked);
    }
}
