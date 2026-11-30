<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Carbon\CarbonInterface;
use Chatom\Agents\Contracts\AgentReplyPruner;
use Chatom\Agents\Data\AgentReplyPruneResult;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AgentReplyRetentionPruner implements AgentReplyPruner
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private SpaceTransactions $transactions,
    ) {}

    public function prune(CarbonInterface $cutoff, int $batchSize = 500): AgentReplyPruneResult
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Agent reply prune batch size must be at least 1.');
        }

        $slotsDeleted = 0;
        $changesDeleted = 0;
        $visited = [];

        foreach ($this->spaces->all() as $space) {
            $owner = DeliveryStorage::owner($this->spaces, $space->spaceId());
            $slotsTable = $owner->table('agent_reply_slots');
            $changesTable = $owner->table('agent_reply_changes');
            $storageKey = $space->connectionName().':'.$slotsTable.':'.$changesTable;

            if (isset($visited[$storageKey])) {
                continue;
            }
            $visited[$storageKey] = true;

            $connection = $this->transactions->connection($space->spaceId());
            $schema = $connection->getSchemaBuilder();

            if (! $schema->hasTable($slotsTable)) {
                continue;
            }

            $hasChanges = $schema->hasTable($changesTable);

            while (true) {
                $batch = $this->transactions->run($space->spaceId(), function () use ($connection, $slotsTable, $changesTable, $hasChanges, $cutoff, $batchSize): array {
                    $slotIds = $connection->table($slotsTable)
                        ->where('updated_at', '<', $cutoff)
                        ->orderBy('id')
                        ->limit($batchSize)
                        ->pluck('id')
                        ->all();

                    if ($slotIds === []) {
                        return ['count' => 0, 'slots' => 0, 'changes' => 0];
                    }

                    $changes = $hasChanges
                        ? $connection->table($changesTable)->whereIn('slot_id', $slotIds)->delete()
                        : 0;
                    $slots = $connection->table($slotsTable)->whereIn('id', $slotIds)->delete();

                    return ['count' => count($slotIds), 'slots' => $slots, 'changes' => $changes];
                });

                $slotsDeleted += $batch['slots'];
                $changesDeleted += $batch['changes'];

                if ($batch['count'] < $batchSize) {
                    break;
                }
            }
        }

        return new AgentReplyPruneResult(slots: $slotsDeleted, changes: $changesDeleted);
    }
}
