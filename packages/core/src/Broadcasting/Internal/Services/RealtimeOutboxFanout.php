<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\ChatManager;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;

/**
 * The shared facts that no broadcasting stage publishes — a message hidden from or restored to the stream by a module's
 * own operation — reach the channel from the outbox, after the transaction commits. The envelope carries ids, status,
 * revision and position, never what the message says and never who moderated it.
 */
final readonly class RealtimeOutboxFanout implements OutboxConsumer
{
    private const array EVENTS = [OutboxEvent::MessageHidden->value, OutboxEvent::MessageRestored->value];

    public function __construct(
        private ChatManager $manager,
        private SpaceTransactions $transactions,
        private EventFamilyRegistry $families,
        private PayloadBudget $budget,
        private EventEnvelopeFactory $envelopes,
    ) {}

    public function key(): string
    {
        return 'realtime';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if (! in_array($record->event, self::EVENTS, true) || $record->topic === null) {
            return false;
        }
        $driver = $this->manager->broadcastDriver($space->driverOverride('broadcast'));

        // No realtime transport selected: nothing was fanned out, so the row settles as it did without the adapter.
        if ($driver instanceof NullBroadcastDriver) {
            return false;
        }
        $family = $this->families->requireWire($record->event);
        $channelId = $record->topic;
        $revision = $record->payload['__resource_revision'] ?? null;
        $position = $record->payload['__channel_position'] ?? null;
        $envelope = $this->envelopes->wrap(
            wireKey: $family,
            id: $record->eventId,
            data: [
                'id' => is_scalar($record->payload['id'] ?? null) ? (string) $record->payload['id'] : '',
                'channel_id' => $channelId,
                'status' => is_scalar($record->payload['status'] ?? null) ? (string) $record->payload['status'] : '',
            ],
            space: $space->getId(),
            actor: null,
            subject: 'channels/'.$channelId,
            revision: is_int($revision) ? $revision : null,
            position: is_int($position) ? $position : null,
        );
        $payload = $this->budget->fit($envelope->toArray());
        $spaceId = $space->spaceId();
        $this->transactions->afterCommit($spaceId, static function () use ($driver, $spaceId, $channelId, $family, $payload): void {
            $driver->toChannel($spaceId, $channelId, $family->type(), $payload);
        });

        // This legacy notification only schedules a callback; it creates no durable delivery row.
        // The durable broadcast producer is a separate additive handler migration.
        return false;
    }
}
