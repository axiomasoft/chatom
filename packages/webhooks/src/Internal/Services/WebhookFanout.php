<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\WebhooksConfig;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

final class WebhookFanout implements OutboxConsumer
{
    public function key(): string
    {
        return 'webhooks';
    }

    public function consume(Panel $panel, OutboxRecord $record): bool
    {
        if (! WebhooksConfig::enabled()) {
            return false;
        }
        $eligible = $this->eligibleEndpoints(panel: $panel, event: $record->event);
        $deliveryIds = [];
        foreach ($eligible as $endpoint) {
            $id = $this->insertDelivery(
                panel: $panel, eventId: $record->eventId, event: $record->event, payload: $record->payload,
                endpointId: (string) $endpoint->id, revision: (int) ($endpoint->revision ?? 1),
            );

            if ($id !== null) {
                $deliveryIds[] = $id;
            }
        }
        $panelId = $panel->getId();
        PanelTransaction::connection($panel)->afterCommit(static function () use ($deliveryIds, $panelId): void {
            foreach ($deliveryIds as $deliveryId) {
                Bus::dispatch(new DeliverWebhook(deliveryId: $deliveryId, panelId: $panelId));
            }
        });

        return $eligible !== [];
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
}
