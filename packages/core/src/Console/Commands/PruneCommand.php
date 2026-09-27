<?php

declare(strict_types=1);

namespace Chatom\Console\Commands;

use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Support\PanelTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Prunes settled companion plumbing (F10): dispatched outbox rows and terminal
 * (delivered|dead) companion deliveries older than the configured retention
 * window. Pending/failed work and active rows are always kept — only fully
 * settled history is reclaimed. Run on a daily schedule.
 */
final class PruneCommand extends Command
{
    protected $signature = 'chatom:prune {--days= : Override the retention window in days}';

    protected $description = 'Prune settled outbox rows and terminal companion deliveries past the retention window';

    public function handle(PanelRegistry $panels): int
    {
        $cutoff = now()->subDays($this->days());

        $outbox = 0;
        $visited = [];

        foreach ($panels->all() as $panel) {
            $storage = $panel->connectionName().':'.$panel->table('outbox');

            if (isset($visited[$storage])) {
                continue;
            }

            $visited[$storage] = true;
            $outbox += $this->pruneOutbox(panel: $panel, cutoff: $cutoff);
        }
        $protected = $this->protectedReceipts(panels: $panels);

        $this->components->info("Pruned {$outbox} outbox row(s). Kept {$protected} operation receipt(s).");

        foreach (LegacyRegistration::pruners(app()) as $pruner) {
            $this->components->info($pruner->prune($panels, $cutoff));
        }

        return self::SUCCESS;
    }

    private function pruneOutbox(Panel $panel, Carbon $cutoff): int
    {
        $connection = PanelTransaction::connection($panel);
        $table = $panel->table('outbox');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        return $connection->table($table)
            ->where('status', 'dispatched')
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

        foreach (LegacyRegistration::pruners(app()) as $pruner) {
            return $pruner->retentionDays();
        }

        return 30;
    }
}
