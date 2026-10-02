<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Console;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;

/** Writes the missing thin migration files of every non-default space (never overwrites). --check: exit 1 if any would be written or conflicts. */
final class SchemaSyncCommand extends Command
{
    protected $signature = 'chatom:schema:sync {--space= : Only this space} {--check : Report without writing}';

    protected $description = 'Write the chatom migration files of every space into the application';

    public function handle(CompiledSchema $schema, SchemaMigrationFiles $files, MigrationJournal $journal, SchemaPaths $paths, Migrator $migrator): int
    {
        $space = $this->option('space');
        $report = $files->sync($schema, $paths->spaceMigrations, $journal->files(), (bool) $this->option('check'), is_string($space) ? $space : null);
        $failed = false;

        foreach ($report as $row) {
            if ($row['action'] === 'present') {
                continue;
            }

            $failed = $failed || in_array($row['action'], ['would-write', 'conflict'], true);
            $this->components->twoColumnDetail("{$row['action']} {$row['migration']}", $row['path']);
        }

        $counts = array_count_values(array_column($report, 'action'));
        ksort($counts);
        $this->line('chatom:schema:sync '.json_encode($counts));

        if (! $this->option('check') && is_dir($paths->spaceMigrations)) {
            $migrator->path($paths->spaceMigrations);
        }

        return $failed || isset($counts['conflict']) ? self::FAILURE : self::SUCCESS;
    }
}
