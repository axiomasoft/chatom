<?php

declare(strict_types=1);

namespace Chatom\Services\Webhooks;

use Chatom\Jobs\DeliverWebhook;
use Chatom\Panels\Panel;
use Chatom\Support\PanelTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

/**
 * Same-connection event intent and destination rows (D21 / N02).
 *
 * The intent is not fanned until every eligible destination revision has a
 * delivery row. Queue jobs are registered after commit. A second call with the
 * same event id does not insert another intent.
 */
final class EventIntentFanout
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function stage(
        Panel $panel,
        string $event,
        string $eventId,
        array $payload,
        ?string $topic = null,
    ): FanoutOutcome {
        if (! config('chatom.webhooks.enabled', true)) {
            return new FanoutOutcome(
                eventId: $eventId,
                status: 'absent',
                eligibleCount: 0,
                replayed: false,
                deliveryIds: [],
            );
        }

        $connection = PanelTransaction::connection($panel);
        $ownsTransaction = $connection->transactionLevel() === 0;

        $expand = function () use ($panel, $event, $eventId, $payload, $topic): FanoutOutcome {
            return $this->expand(
                panel: $panel,
                event: $event,
                eventId: $eventId,
                payload: $payload,
                topic: $topic,
            );
        };

        $outcome = $ownsTransaction
            ? $connection->transaction($expand)
            : $expand();

        if ($outcome->deliveryIds !== []) {
            $deliveryIds = $outcome->deliveryIds;
            $panelId = $panel->getId();
            $connection->afterCommit(static function () use ($deliveryIds, $panelId): void {
                foreach ($deliveryIds as $deliveryId) {
                    Bus::dispatch(new DeliverWebhook(deliveryId: $deliveryId, panelId: $panelId));
                }
            });
        }

        return $outcome;
    }

    /**
     * Complete one still-open intent that is already locked by the caller.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    public function completeLocked(Panel $panel, array $row): array
    {
        $outcome = $this->expand(
            panel: $panel,
            event: (string) $row['event'],
            eventId: (string) $row['event_id'],
            payload: $this->payload($row['payload'] ?? []),
            topic: isset($row['topic']) ? (string) $row['topic'] : null,
        );

        return $outcome->deliveryIds;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function expand(
        Panel $panel,
        string $event,
        string $eventId,
        array $payload,
        ?string $topic,
    ): FanoutOutcome {
        $connection = PanelTransaction::connection($panel);
        $outbox = $panel->table('outbox');
        $existing = $connection->table($outbox)->where('event_id', $eventId)->first();

        if ($existing !== null && in_array((string) $existing->status, ['fanned', 'settled', 'dispatched'], true)) {
            return new FanoutOutcome(
                eventId: $eventId,
                status: (string) $existing->status,
                eligibleCount: (int) $connection->table($panel->table('webhook_deliveries'))
                    ->where('event_id', $eventId)
                    ->count(),
                replayed: true,
                deliveryIds: [],
            );
        }

        if ($existing === null) {
            try {
                $connection->table($outbox)->insert([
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
            } catch (UniqueConstraintViolationException) {
                return $this->expand(
                    panel: $panel,
                    event: $event,
                    eventId: $eventId,
                    payload: $payload,
                    topic: $topic,
                );
            }
        }

        $eligible = $this->eligibleEndpoints(panel: $panel, event: $event);
        $deliveryIds = [];

        foreach ($eligible as $endpoint) {
            $deliveryId = $this->insertDelivery(
                panel: $panel,
                eventId: $eventId,
                event: $event,
                payload: $payload,
                endpointId: (string) $endpoint->id,
                revision: (int) ($endpoint->revision ?? 1),
            );

            if ($deliveryId !== null) {
                $deliveryIds[] = $deliveryId;
            }
        }

        $status = $eligible === [] ? 'settled' : 'fanned';

        $connection->table($outbox)->where('event_id', $eventId)->update([
            'status' => $status,
            'dispatched_at' => now(),
            'updated_at' => now(),
        ]);

        return new FanoutOutcome(
            eventId: $eventId,
            status: $status,
            eligibleCount: count($eligible),
            replayed: false,
            deliveryIds: $deliveryIds,
        );
    }

    /**
     * @return list<object>
     */
    private function eligibleEndpoints(Panel $panel, string $event): array
    {
        $connection = PanelTransaction::connection($panel);
        $rows = $connection->table($panel->table('webhook_endpoints'))
            ->where('is_active', true)
            ->get();

        $eligible = [];

        foreach ($rows as $row) {
            $events = json_decode((string) $row->events, true);
            $subscribed = is_array($events) && in_array($event, $events, true);
            $samePanel = ! isset($row->panel) || (string) $row->panel === '' || (string) $row->panel === $panel->getId();
            $storage = isset($row->storage_connection) ? (string) $row->storage_connection : '';
            $sameStorage = $storage === '' || $storage === $panel->connectionName();
            $scope = isset($row->delivery_scope) ? (string) $row->delivery_scope : 'storage';

            if (! $subscribed) {
                continue;
            }

            if ($scope === 'trusted_global' && $this->trustedForPanel(row: $row, panelId: $panel->getId())) {
                $eligible[] = $row;

                continue;
            }

            if ($scope !== 'trusted_global' && $samePanel && $sameStorage && ! (bool) ($row->allow_cross_scope ?? false)) {
                $eligible[] = $row;
            }
        }

        return $eligible;
    }

    private function trustedForPanel(object $row, string $panelId): bool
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

        return in_array($panelId, $list, true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function insertDelivery(
        Panel $panel,
        string $eventId,
        string $event,
        array $payload,
        string $endpointId,
        int $revision,
    ): ?string {
        $connection = PanelTransaction::connection($panel);
        $table = $panel->table('webhook_deliveries');
        $destination = $endpointId.':'.$revision;
        $existing = $connection->table($table)
            ->where('event_id', $eventId)
            ->where('destination_revision', $destination)
            ->value('id');

        if ($existing !== null) {
            return (string) $existing;
        }

        $id = (string) Str::uuid7();

        try {
            $connection->table($table)->insert([
                'id' => $id,
                'endpoint_id' => $endpointId,
                'event_id' => $eventId,
                'destination_revision' => $destination,
                'event' => $event,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'next_retry_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            $id = $connection->table($table)
                ->where('event_id', $eventId)
                ->where('destination_revision', $destination)
                ->value('id');

            return $id === null ? null : (string) $id;
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            return null;
        }

        return $id;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $state = $exception->errorInfo[0] ?? null;

        return in_array($state, ['23000', '23505'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(mixed $stored): array
    {
        if (is_array($stored)) {
            return $stored;
        }

        if (! is_string($stored) || $stored === '') {
            return [];
        }

        $decoded = json_decode($stored, true);

        return is_array($decoded) ? $decoded : [];
    }
}
