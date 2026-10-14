<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal\Console;

use Chatom\Outbox\Internal\OutboxRelay;
use Illuminate\Console\Command;

/**
 * Drains the transactional outbox and completes still-open intents. Module-agnostic: every registered
 * OutboxConsumer fans out inside the claim transaction, so the command knows nothing about them. Idempotent;
 * schedule it withoutOverlapping() or run it as a worker.
 */
final class RelayCommand extends Command
{
    protected $signature = 'chatom:relay {--limit= : Max outbox rows to drain this tick}';

    protected $description = 'Drain pending outbox rows and complete open intents';

    public function handle(OutboxRelay $relay): int
    {
        $relayed = $relay->process(limit: $this->limit());

        $this->components->info("Relayed {$relayed} outbox event(s).");

        return self::SUCCESS;
    }

    private function limit(): int
    {
        $limit = $this->option('limit');

        return is_numeric($limit) && (int) $limit > 0 ? (int) $limit : 100;
    }
}
