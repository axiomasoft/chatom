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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

#[Internal]
final readonly class WebhookFanout implements OutboxConsumer
{
    public function __construct(
        private SpaceTransactions $transactions,
        private ?EventFamilyRegistry $families = null,
    ) {}

    public function key(): string
    {
        return 'webhooks';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if (! (($this->families ?? resolve(EventFamilyRegistry::class))->findWire($record->event)?->shared() ?? false)) {
            return false;
        }
        $eligible = $this->eligibleEndpoints(space: $space, event: $record->event);
        if ($eligible === []) {
            return false;
        }

        $encodedPayload = json_encode($record->payload, JSON_THROW_ON_ERROR);
        $deliveryIds = [];
        foreach ($eligible as $endpoint) {
            $deliveryIds[] = $this->insertDelivery(
                space: $space, eventId: $record->eventId, event: $record->event, encodedPayload: $encodedPayload,
                endpointId: $endpoint['id'], revision: $endpoint['revision'],
            );
        }

        $spaceId = $space->spaceId();
        $this->transactions->afterCommit($spaceId, static function () use ($deliveryIds, $spaceId): void {
            foreach ($deliveryIds as $deliveryId) {
                Bus::dispatch(new DeliverWebhook(deliveryId: $deliveryId, space: $spaceId));
            }
        });

        return true;
    }

    /**
     * @return list<array{id: string, revision: int}>
     */
    private function eligibleEndpoints(Space $space, string $event): array
    {
        $connection = $this->transactions->connection($space->spaceId());
        $rows = $connection->table($space->table('webhook_endpoints'))
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->get(['id', 'events', 'space', 'storage_connection', 'delivery_scope', 'scope_allowlist', 'allow_cross_scope', 'revision']);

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

    private function insertDelivery(
        Space $space,
        string $eventId,
        string $event,
        string $encodedPayload,
        string $endpointId,
        int $revision,
    ): string {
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

        $now = now();
        $row = [
            'endpoint_id' => $endpointId,
            'event_id' => $eventId,
            'destination_revision' => $destination,
            'event' => $event,
            'payload' => $encodedPayload,
            'status' => WebhookDeliveryStatus::Pending->value,
            'attempts' => 0,
            'next_retry_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        try {
            // The row key follows the id strategy of the space: a bigint table keys by auto-increment.
            // A savepoint: on pgsql a unique violation aborts the enclosing outbox transaction otherwise.
            $id = $this->transactions->run($space->spaceId(), fn (): string => match (IdStrategy::from($space->idStrategyKey())) {
                IdStrategy::Bigint => (string) $connection->table($table)->insertGetId($row),
                IdStrategy::Ulid => $this->insertKeyed($connection, $table, (string) Str::ulid(), $row),
                IdStrategy::Uuid7 => $this->insertKeyed($connection, $table, (string) Str::uuid7(), $row),
            });
        } catch (UniqueConstraintViolationException $exception) {
            $id = $connection->table($table)
                ->where('event_id', $eventId)
                ->where('destination_revision', $destination)
                ->value('id');

            // Only the event/destination collision is an idempotent replay. An unrelated key
            // collision or another integrity failure must leave the outbox intent uncommitted.
            if ($id === null) {
                throw $exception;
            }

            return StoredValue::string($id);
        }

        return $id;
    }

    /** @param  array<string, mixed>  $row */
    private function insertKeyed(ConnectionInterface $connection, string $table, string $id, array $row): string
    {
        $connection->table($table)->insert(['id' => $id, ...$row]);

        return $id;
    }
}
