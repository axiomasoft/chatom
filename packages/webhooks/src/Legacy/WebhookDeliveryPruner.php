<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy;

use Carbon\CarbonInterface;
use Chatom\Plugins\Legacy\Pruner;
use Chatom\Spaces\Space;
use Chatom\Spaces\SpaceRegistry;
use Chatom\Spaces\SpaceTransaction;
use Chatom\Webhooks\WebhooksConfig;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class WebhookDeliveryPruner implements Pruner
{
    public function retentionDays(): int
    {
        return WebhooksConfig::retentionDays();
    }

    public function prune(SpaceRegistry $spaces, CarbonInterface $cutoff): string
    {
        $count = 0;
        $visited = [];
        foreach ($spaces->all() as $space) {
            $storage = $space->connectionName().':'.$space->table('webhook_deliveries');

            if (isset($visited[$storage])) {
                continue;
            }
            $visited[$storage] = true;
            $count += $this->pruneDeliveries($space, $cutoff);
        }

        return "Pruned {$count} webhook delivery(ies).";
    }

    private function pruneDeliveries(Space $space, CarbonInterface $cutoff): int
    {
        $connection = SpaceTransaction::connection($space);
        $table = $space->table('webhook_deliveries');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        return $connection->table($table)
            ->whereIn('status', ['delivered', 'dead'])
            ->where('created_at', '<', $cutoff)
            ->delete();
    }
}
