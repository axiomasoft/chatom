<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Console;

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\Internal\Services\SchemaStatus;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Console\Command;

/**
 * space × component × step table: applied | pending | missing-file | applied-without-file | installed-inactive | orphaned, refined with
 * table presence (missing-object: applied but a created table is absent; unexpected-object: pending but present).
 * Exit 1 when anything but applied, pending or installed-inactive is found.
 */
final class SchemaStatusCommand extends Command
{
    protected $signature = 'chatom:schema:status {--space= : Only this space} {--json : Machine-readable output}';

    protected $description = 'Show the chatom schema steps of every space and their state';

    public function handle(CompiledSchema $schema, SchemaStatus $status, SchemaStepRunner $runner, MigrationJournal $journal): int
    {
        $space = $this->option('space');
        $rows = $status->rows($schema, $journal->ran(), $journal->files(), is_string($space) ? $space : null, $this->offeredSpaces());

        foreach ($rows as $i => $row) {
            $target = $schema->space($row['space']);

            if (! $target instanceof SchemaSpace || ! in_array($row['state'], ['applied', 'pending'], true)) {
                continue;
            }

            $connection = $runner->connection($target);
            $planned = $schema->find($row['space'], $row['component'], $row['step']);
            $created = $planned instanceof PlannedStep ? $runner->createdBy($target, $planned, $connection) : [];
            $prefix = strlen($connection->getTablePrefix());
            $present = array_filter($created, static fn (string $table): bool => $connection->getSchemaBuilder()->hasTable(substr($table, $prefix)));

            if ($row['state'] === 'applied' && count($present) < count($created)) {
                $rows[$i]['state'] = 'missing-object';
            } elseif ($row['state'] === 'pending' && $present !== []) {
                $rows[$i]['state'] = 'unexpected-object';
            }
        }

        if ($this->option('json')) {
            $this->line(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['space', 'component', 'step', 'state'], array_map(static fn (array $row): array => [$row['space'], $row['component'], $row['step'], $row['state']], $rows));
        }

        $bad = array_filter($rows, static fn (array $row): bool => ! in_array($row['state'], ['applied', 'pending', 'installed-inactive'], true));

        return $bad === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<string> spaces named by inactive modules (module providers register them under this key) */
    private function offeredSpaces(): array
    {
        $spaces = $this->laravel->bound('chatom.modules.offered-spaces') ? $this->laravel->make('chatom.modules.offered-spaces') : [];

        return is_array($spaces) ? array_values(array_filter($spaces, is_string(...))) : [];
    }
}
