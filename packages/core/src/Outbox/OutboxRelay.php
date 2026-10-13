<?php

declare(strict_types=1);

namespace Chatom\Outbox;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;

/**
 * Wakes delivery rows that the domain transaction already fanned out, and
 * finishes any still-open intent on the space connection before enqueue.
 *
 * Claim and destination inserts commit together. Jobs run only after commit.
 * SKIP LOCKED on PostgreSQL keeps workers from blocking; it is not an order.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class OutboxRelay
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private OutboxWriter $writer,
    ) {}

    public function process(int $limit = 100): int
    {
        $processed = 0;

        foreach ($this->spaces->all() as $space) {
            if ($processed >= $limit) {
                break;
            }

            $processed += $this->processSpace(space: $space, limit: $limit - $processed);
        }

        return $processed;
    }

    private function processSpace(Space $space, int $limit): int
    {
        $connection = $this->transactions->connection($space->spaceId());
        $table = $space->table('outbox');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $claimed = $this->transactions->run($space->spaceId(), function () use ($connection, $table, $space, $limit): array {
            $query = $connection->table($table)
                ->whereIn('status', ['pending', 'open'])
                ->where('available_at', '<=', now())
                ->oldest('available_at')
                ->limit($limit);

            if ($connection->getDriverName() === 'pgsql') {
                $query->lock('FOR UPDATE SKIP LOCKED');
            } else {
                $query->lockForUpdate();
            }

            $rows = $query->get();
            $jobs = [];

            foreach ($rows as $row) {
                $jobs[Values::string($row->event_id)] = $this->writer->completeLocked(
                    space: $space,
                    row: Values::record((array) $row),
                );
            }

            return $jobs;
        });

        return count($claimed);
    }
}
