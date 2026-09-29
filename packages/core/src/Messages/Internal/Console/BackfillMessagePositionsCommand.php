<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Console;

use Chatom\Messages\Internal\Actions\BackfillMessagePositions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Console\Command;

/**
 * Assign channel positions to legacy messages (D20 backfill path).
 */
final class BackfillMessagePositionsCommand extends Command
{
    protected $signature = 'chatom:backfill-message-positions {space=default : Space id}';

    protected $description = 'Backfill message positions for rows missing a position';

    public function handle(BackfillMessagePositions $backfill, SpaceRegistry $spaces): int
    {
        $space = $spaces->get((string) $this->argument('space'));
        $backfill->execute(space: $space);
        $this->components->info("Backfilled message positions for space [{$space->getId()}].");

        return self::SUCCESS;
    }
}
