<?php

declare(strict_types=1);

namespace Chatom\Outbox;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Data\OutboxStageResult;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;

/** Stages and consumes events atomically on the space connection.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class OutboxWriter implements OutboundEventSink
{
    public function __construct(
        private SpaceTransactions $transactions, private SpaceDefinitions $spaces) {}

    /** @param array<string, mixed> $payload */
    public function dispatch(OutboxEvent $event, array $payload, ?string $space = null): void
    {
        $eventId = is_string($payload['event_id'] ?? null) && $payload['event_id'] !== ''
            ? $payload['event_id'] : (string) Str::uuid7();
        $topic = isset($payload['channel_id']) ? Values::string($payload['channel_id']) : null;
        $this->stage($this->spaces->get(SpaceId::from($space ?? 'default')), $event->value, $eventId, $payload, $topic);
    }

    /** @param array<string, mixed> $payload */
    public function stage(Space $space, string $event, string $eventId, array $payload, ?string $topic = null): OutboxStageResult
    {
        $connection = $this->transactions->connection($space->spaceId());
        $run = fn (): OutboxStageResult => $this->expand($space, $event, $eventId, $payload, $topic);

        return $connection->transactionLevel() === 0 ? $this->transactions->run($space->spaceId(), $run) : $run();
    }

    /**
     * @internal Called by the core outbox relay on a row it holds locked; not part of the supported surface.
     *
     * @param  array<string, mixed>  $row
     */
    public function completeLocked(Space $space, array $row): OutboxStageResult
    {
        $stored = $row['payload'] ?? [];
        $payload = is_string($stored) ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : $stored;

        return $this->expand(
            $space, Values::string($row['event']), Values::string($row['event_id']),
            is_array($payload) ? Values::record($payload) : [], isset($row['topic']) ? Values::string($row['topic']) : null,
        );
    }

    /** @param array<string, mixed> $payload */
    private function expand(Space $space, string $event, string $eventId, array $payload, ?string $topic): OutboxStageResult
    {
        $connection = $this->transactions->connection($space->spaceId());
        $table = $space->table('outbox');
        // Laravel's insertOrIgnore uses ON CONFLICT DO NOTHING on PostgreSQL;
        // a duplicate does not poison the enclosing domain transaction.
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $inserted = $connection->table($table)->insertOrIgnore([
            ...$this->key($space),
            'event_id' => $eventId,
            'space' => $space->getId(),
            'topic' => $topic,
            'event' => $event,
            'payload' => $encoded,
            'available_at' => now(),
            'status' => 'open',
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // A row this transaction just inserted is already locked by it and holds exactly these values, so consumers
        // get the payload as stored (decoded JSON) without a read-back. Only an existing event (a replay or a relay
        // retry) is read under lock for its stored state.
        $record = $inserted === 1
            ? $this->record(eventId: $eventId, event: $event, payload: $encoded, topic: $topic)
            : $this->lockExisting(connection: $connection, table: $table, eventId: $eventId);

        if (! $record instanceof OutboxRecord) {
            return new OutboxStageResult($eventId, $record, true, []);
        }
        $worked = [];

        foreach (resolve(PluginContributions::class)->outboxConsumers() as $consumer) {
            if ($consumer->consume($space, $record)) {
                $worked[] = $consumer->key();
            }
        }
        $status = $worked === [] ? 'settled' : 'fanned';
        $connection->table($table)->where('event_id', $eventId)->update([
            'status' => $status, 'dispatched_at' => now(), 'updated_at' => now(),
        ]);

        return new OutboxStageResult($eventId, $status, false, $worked);
    }

    /**
     * The row key in the id strategy of the space: a bigint outbox keys by auto-increment, a string key is generated.
     * The identity of an event is `event_id`, never the row key.
     *
     * @return array{id?: string}
     */
    private function key(Space $space): array
    {
        return match (IdStrategy::from($space->idStrategyKey())) {
            IdStrategy::Bigint => [],
            IdStrategy::Ulid => ['id' => (string) Str::ulid()],
            IdStrategy::Uuid7 => ['id' => (string) Str::uuid7()],
        };
    }

    /** The stored record of an event still to expand, or the terminal status it already reached. */
    private function lockExisting(ConnectionInterface $connection, string $table, string $eventId): OutboxRecord|string
    {
        $row = $connection->table($table)->where('event_id', $eventId)->lockForUpdate()->first();

        if ($row === null) {
            throw new RuntimeException('Outbox intent was not recorded.');
        }

        if (! in_array(Values::string($row->status), ['open', 'pending'], true)) {
            return Values::string($row->status);
        }

        return $this->record(
            eventId: $eventId,
            event: Values::string($row->event),
            payload: Values::string($row->payload),
            topic: $row->topic === null ? null : Values::string($row->topic),
        );
    }

    private function record(string $eventId, string $event, string $payload, ?string $topic): OutboxRecord
    {
        $stored = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        return new OutboxRecord($eventId, $event, is_array($stored) ? Values::record($stored) : [], $topic);
    }
}
