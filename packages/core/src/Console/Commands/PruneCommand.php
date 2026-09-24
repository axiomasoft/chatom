<?php

declare(strict_types=1);

namespace Chatom\Console\Commands;

use Chatom\Models\Webhooks\OutboxMessage;
use Chatom\Models\Webhooks\WebhookDelivery;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\Config;
use Chatom\Support\PanelTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Prunes settled webhook plumbing (F10): dispatched outbox rows and terminal
 * (delivered|dead) webhook deliveries older than the configured retention
 * window. Pending/failed work and active rows are always kept — only fully
 * settled history is reclaimed. Run on a daily schedule.
 */
final class PruneCommand extends Command
{
    protected $signature = 'chatom:prune {--days= : Override the retention window in days}';

    protected $description = 'Prune settled outbox rows and terminal webhook deliveries past the retention window';

    public function handle(PanelRegistry $panels): int
    {
        $cutoff = now()->subDays($this->days());

        $outbox = $this->pruneOutbox(cutoff: $cutoff);
        $deliveries = $this->pruneDeliveries(cutoff: $cutoff);
        $protected = $this->protectedReceipts(panels: $panels);

        $this->components->info("Pruned {$outbox} outbox row(s) and {$deliveries} webhook delivery(ies). Kept {$protected} operation receipt(s).");

        return self::SUCCESS;
    }

    private function pruneOutbox(Carbon $cutoff): int
    {
        /** @var class-string<OutboxMessage> $outboxClass */
        $outboxClass = Config::model('outbox');

        return $outboxClass::query()
            ->where('status', 'dispatched')
            ->where('created_at', '<', $cutoff)
            ->delete();
    }

    private function pruneDeliveries(Carbon $cutoff): int
    {
        /** @var class-string<WebhookDelivery> $deliveryClass */
        $deliveryClass = Config::model('webhook_delivery');

        return $deliveryClass::query()
            ->whereIn('status', ['delivered', 'dead'])
            ->where('created_at', '<', $cutoff)
            ->delete();
    }

    /**
     * D19 has no measured retry horizon, so no receipt row is eligible.
     * `idempotency.ttl` is not this window. In-flight, rolled-back and
     * committed rows, including deleted and purged resources, stay.
     */
    private function protectedReceipts(PanelRegistry $panels): int
    {
        $protected = 0;

        foreach ($panels->all() as $panel) {
            $connection = PanelTransaction::connection($panel);
            $table = $panel->table('receipts');

            if (! $connection->getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            $protected += $connection->table($table)
                ->whereIn('state', ['in_flight', 'committed', 'rolled_back'])
                ->whereIn('retention', ['active', 'resource_deleted', 'resource_purged'])
                ->count();
        }

        return $protected;
    }

    private function days(): int
    {
        $days = $this->option('days');

        if (is_numeric($days) && (int) $days >= 0) {
            return (int) $days;
        }

        return Config::webhookRetentionDays();
    }
}
