<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Console;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Illuminate\Console\Command;

/**
 * Prints the compiled stage graph: `php artisan chatom:pipelines [operation]`.
 */
final class PipelinesCommand extends Command
{
    protected $signature = 'chatom:pipelines {operation? : e.g. message.send}';

    protected $description = 'List the compiled operation pipelines (phase, stage id, handler, conditions)';

    public function handle(RuntimeDefinitions $definitions): int
    {
        $operation = $this->argument('operation');
        $lines = is_string($operation)
            ? $definitions->pipelines->get($operation)->describe()
            : $definitions->pipelines->describe();

        foreach ($lines as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
