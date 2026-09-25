<?php

declare(strict_types=1);

namespace Chatom\Services\Webhooks;

use Chatom\Jobs\DeliverWebhook;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\PanelTransaction;
use Illuminate\Support\Facades\Bus;

/**
 * Wakes delivery rows that the domain transaction already fanned out, and
 * finishes any still-open intent on the panel connection before enqueue.
 *
 * Claim and destination inserts commit together. Jobs run only after commit.
 * SKIP LOCKED on PostgreSQL keeps workers from blocking; it is not an order.
 */
final class OutboxRelay
{
    public function __construct(
        private PanelRegistry $panels,
        private EventIntentFanout $fanout,
    ) {}

    public function process(int $limit = 100): int
    {
        $processed = 0;

        foreach ($this->panels->all() as $panel) {
            if ($processed >= $limit) {
                break;
            }

            $processed += $this->processPanel(panel: $panel, limit: $limit - $processed);
        }

        return $processed;
    }

    private function processPanel(Panel $panel, int $limit): int
    {
        $connection = PanelTransaction::connection($panel);
        $table = $panel->table('outbox');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $claimed = $connection->transaction(function () use ($connection, $table, $panel, $limit): array {
            $query = $connection->table($table)
                ->whereIn('status', ['pending', 'open'])
                ->where('available_at', '<=', now())
                ->orderBy('available_at')
                ->limit($limit);

            if ($connection->getDriverName() === 'pgsql') {
                $query->lock('FOR UPDATE SKIP LOCKED');
            } else {
                $query->lockForUpdate();
            }

            $rows = $query->get();
            $jobs = [];

            foreach ($rows as $row) {
                $jobs[(string) $row->event_id] = $this->fanout->completeLocked(
                    panel: $panel,
                    row: (array) $row,
                );
            }

            return $jobs;
        });

        foreach ($claimed as $deliveryIds) {
            foreach ($deliveryIds as $deliveryId) {
                Bus::dispatch(new DeliverWebhook(deliveryId: $deliveryId, panelId: $panel->getId()));
            }
        }

        return count($claimed);
    }
}
