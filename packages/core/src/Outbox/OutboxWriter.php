<?php

declare(strict_types=1);

namespace Chatom\Outbox;

use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\Internal\IntegrationEventFanout;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Contracts\RestrictedOutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Data\OutboxStageResult;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\OutboxRowStatus;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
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

    /** Age of the oldest due event in this originating space; aliases share storage, not backlog attribution. */
    public function pendingAgeSeconds(SpaceId $space): float
    {
        $connection = $this->transactions->connection($space);
        $table = DeliveryStorage::table($this->spaces, $space, 'outbox');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0.0;
        }
        $now = DeliveryClock::read($connection);
        $oldest = $connection->table($table)->where('space', $space->value)
            ->whereIn('status', OutboxRowStatus::values(OutboxRowStatus::Open, OutboxRowStatus::Pending))
            ->where('available_at', '<=', $now->format('Y-m-d H:i:s'))->min('available_at');

        return is_string($oldest) && $oldest !== ''
            ? (float) max(0, $now->getTimestamp() - new DateTimeImmutable($oldest, new DateTimeZone('UTC'))->getTimestamp())
            : 0.0;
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
        $table = DeliveryStorage::table($this->spaces, $space->spaceId(), 'outbox');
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
            'available_at' => DeliveryClock::now($connection),
            'status' => OutboxRowStatus::Open->value,
            'attempts' => 0,
            'created_at' => DeliveryClock::now($connection),
            'updated_at' => DeliveryClock::now($connection),
        ]);

        // A row this transaction just inserted is already locked by it and holds exactly these values, so consumers
        // get the payload as stored (decoded JSON) without a read-back. Only an existing event (a replay or a relay
        // retry) is read under lock for its stored state.
        $record = $inserted === 1
            ? $this->record(eventId: $eventId, event: $event, payload: $encoded, topic: $topic)
            : $this->lockExisting(owner: $space, eventId: $eventId,
                space: $space->getId(), event: $event, payload: $encoded, topic: $topic);

        if (! $record instanceof OutboxRecord) {
            return new OutboxStageResult($eventId, $record, true, []);
        }
        $worked = [];

        foreach (resolve(PluginContributions::class)->outboxConsumers() as $consumer) {
            // Restricted new facts require an exact registered subscription and its recipient policy.
            // Historical enum events retain their existing consumer path.
            if (isset($record->payload['__integration'])
                && ! (resolve(EventFamilyRegistry::class)->findWire($record->event)?->shared() ?? false)
                && ! $consumer instanceof IntegrationEventFanout
                && (! $consumer instanceof RestrictedOutboxConsumer || ! in_array($record->event, $consumer->families(), true))) {
                continue;
            }

            if ($consumer->consume($space, $record)) {
                $worked[] = $consumer->key();
            }
        }
        $status = ($worked === [] ? OutboxRowStatus::Settled : OutboxRowStatus::Fanned)->value;
        $connection->table($table)->where('event_id', $eventId)->update([
            'status' => $status, 'dispatched_at' => DeliveryClock::now($connection), 'updated_at' => DeliveryClock::now($connection),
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
    private function lockExisting(Space $owner, string $eventId, string $space, string $event, string $payload, ?string $topic): OutboxRecord|string
    {
        $row = $this->transactions->connection($owner->spaceId())
            ->table(DeliveryStorage::owner($this->spaces, $owner->spaceId())->table('outbox'))
            ->where('event_id', $eventId)->lockForUpdate()->first();

        if ($row === null) {
            throw new RuntimeException('Outbox intent was not recorded.');
        }

        if ($row->space !== $space || $row->event !== $event || $row->topic !== $topic
            || CanonicalJson::of(Values::record(json_decode(Values::string($row->payload), true, flags: JSON_THROW_ON_ERROR)))
                !== CanonicalJson::of(Values::record(json_decode($payload, true, flags: JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('OUTBOX_INTENT_CONFLICT');
        }

        if (! in_array(Values::string($row->status), OutboxRowStatus::values(OutboxRowStatus::Open, OutboxRowStatus::Pending), true)) {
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
