<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Console;

use Chatom\Messages\Internal\Actions\BackfillMessagePositions;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Console\Command;

/**
 * Assign channel positions to legacy messages (D20 backfill path).
 */
final class BackfillMessagePositionsCommand extends Command
{
    protected $signature = 'chatom:backfill-message-positions {panel=default : Panel id}';

    protected $description = 'Backfill message positions for rows missing a position';

    public function handle(BackfillMessagePositions $backfill, PanelRegistry $panels): int
    {
        $panel = $panels->get((string) $this->argument('panel'));
        $backfill->execute(panel: $panel);
        $this->components->info("Backfilled message positions for panel [{$panel->getId()}].");

        return self::SUCCESS;
    }
}
