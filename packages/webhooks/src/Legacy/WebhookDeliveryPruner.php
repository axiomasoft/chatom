<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy;

use Carbon\CarbonInterface;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Plugins\Legacy\Pruner;
use Chatom\Support\PanelTransaction;
use Chatom\Webhooks\WebhooksConfig;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class WebhookDeliveryPruner implements Pruner
{
    public function retentionDays(): int
    {
        return WebhooksConfig::retentionDays();
    }

    public function prune(PanelRegistry $panels, CarbonInterface $cutoff): string
    {
        $count = 0;
        $visited = [];
        foreach ($panels->all() as $panel) {
            $storage = $panel->connectionName().':'.$panel->table('webhook_deliveries');

            if (isset($visited[$storage])) {
                continue;
            }
            $visited[$storage] = true;
            $count += $this->pruneDeliveries($panel, $cutoff);
        }

        return "Pruned {$count} webhook delivery(ies).";
    }

    private function pruneDeliveries(Panel $panel, CarbonInterface $cutoff): int
    {
        $connection = PanelTransaction::connection($panel);
        $table = $panel->table('webhook_deliveries');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        return $connection->table($table)
            ->whereIn('status', ['delivered', 'dead'])
            ->where('created_at', '<', $cutoff)
            ->delete();
    }
}
