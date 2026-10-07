<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy\Internal;

use Carbon\CarbonInterface;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class WebhookDeliveryPruner implements RetentionPruner
{
    public function __construct(private readonly WebhookDeliveryPolicy $policy) {}

    public function retentionDays(): int
    {
        return $this->policy->retentionDays;
    }

    public function prune(SpaceDefinitions $spaces, CarbonInterface $cutoff): string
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
        $connection = resolve(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));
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
