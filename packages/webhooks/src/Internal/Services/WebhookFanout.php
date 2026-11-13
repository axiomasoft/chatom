<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Events\EventFamilyRegistry;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

final class WebhookFanout implements OutboxConsumer
{
    public function __construct(private readonly SpaceTransactions $transactions) {}

    public function key(): string
    {
        return 'webhooks';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if (! (resolve(EventFamilyRegistry::class)->findWire($record->event)?->shared() ?? false)) {
            return false;
        }
        $eligible = $this->eligibleEndpoints(space: $space, event: $record->event);
        $deliveryIds = [];
        foreach ($eligible as $endpoint) {
            $id = $this->insertDelivery(
                space: $space, eventId: $record->eventId, event: $record->event, payload: $record->payload,
                endpointId: $endpoint['id'], revision: $endpoint['revision'],
            );

            if ($id !== null) {
                $deliveryIds[] = $id;
            }
        }
        $spaceId = $space->spaceId();
        $this->transactions->afterCommit($space->spaceId(), static function () use ($deliveryIds, $spaceId): void {
            foreach ($deliveryIds as $deliveryId) {
                Bus::dispatch(new DeliverWebhook(deliveryId: $deliveryId, space: $spaceId));
            }
        });

        return $eligible !== [];
    }

    /**
     * @return list<array{id: string, revision: int}>
     */
    private function eligibleEndpoints(Space $space, string $event): array
    {
        $connection = $this->transactions->connection($space->spaceId());
        $rows = $connection->table($space->table('webhook_endpoints'))
            ->where('is_active', true)
            ->get();

        $eligible = [];

        foreach ($rows as $row) {
            $events = json_decode(StoredValue::string($row->events), true);
            $subscribed = is_array($events) && in_array($event, $events, true);
            $sameSpace = ! isset($row->space) || StoredValue::string($row->space) === '' || StoredValue::string($row->space) === $space->getId();
            $storage = isset($row->storage_connection) ? StoredValue::string($row->storage_connection) : '';
            $sameStorage = $storage === '' || $storage === $space->connectionName();
            $scope = isset($row->delivery_scope) ? StoredValue::string($row->delivery_scope) : 'storage';

            if (! $subscribed) {
                continue;
            }

            if ($scope === 'trusted_global' && $this->trustedForSpace(row: $row, spaceId: $space->getId())) {
                $eligible[] = ['id' => StoredValue::string($row->id), 'revision' => StoredValue::integer($row->revision ?? 1)];

                continue;
            }

            if ($scope !== 'trusted_global' && $sameSpace && $sameStorage && ! (bool) ($row->allow_cross_scope ?? false)) {
                $eligible[] = ['id' => StoredValue::string($row->id), 'revision' => StoredValue::integer($row->revision ?? 1)];
            }
        }

        return $eligible;
    }

    private function trustedForSpace(object $row, string $spaceId): bool
    {
        $raw = $row->scope_allowlist ?? null;
        $list = is_string($raw) ? json_decode($raw, true) : $raw;

        if (! is_array($list) || $list === []) {
            return false;
        }

        foreach ($list as $id) {
            if (! is_string($id) || $id === '' || str_contains($id, '*')) {
                return false;
            }
        }

        return in_array($spaceId, $list, true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function insertDelivery(
        Space $space,
        string $eventId,
        string $event,
        array $payload,
        string $endpointId,
        int $revision,
    ): ?string {
        $connection = $this->transactions->connection($space->spaceId());
        $table = $space->table('webhook_deliveries');
        $destination = $endpointId.':'.$revision;
        $existing = $connection->table($table)
            ->where('event_id', $eventId)
            ->where('destination_revision', $destination)
            ->value('id');

        if ($existing !== null) {
            return StoredValue::string($existing);
        }

        $row = [
            'endpoint_id' => $endpointId,
            'event_id' => $eventId,
            'destination_revision' => $destination,
            'event' => $event,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'status' => WebhookDeliveryStatus::Pending->value,
            'attempts' => 0,
            'next_retry_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        try {
            // The row key follows the id strategy of the space: a bigint table keys by auto-increment.
            // A savepoint: on pgsql a unique violation aborts the enclosing outbox transaction otherwise.
            $id = $this->transactions->run($space->spaceId(), fn (): string => match (IdStrategy::from($space->idStrategyKey())) {
                IdStrategy::Bigint => (string) $connection->table($table)->insertGetId($row),
                IdStrategy::Ulid => self::insertKeyed($connection, $table, (string) Str::ulid(), $row),
                IdStrategy::Uuid7 => self::insertKeyed($connection, $table, (string) Str::uuid7(), $row),
            });
        } catch (UniqueConstraintViolationException) {
            $id = $connection->table($table)
                ->where('event_id', $eventId)
                ->where('destination_revision', $destination)
                ->value('id');

            return $id === null ? null : StoredValue::string($id);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            return null;
        }

        return $id;
    }

    /** @param  array<string, mixed>  $row */
    private static function insertKeyed(ConnectionInterface $connection, string $table, string $id, array $row): string
    {
        $connection->table($table)->insert(['id' => $id, ...$row]);

        return $id;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $state = $exception->errorInfo[0] ?? null;

        return in_array($state, ['23000', '23505'], true);
    }
}
