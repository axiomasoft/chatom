<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Console;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaFinding;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Illuminate\Console\Command;

/** Compares each space's actual schema with the schema its applied steps produce. Exit 1 on any finding. Read-only. */
final class SchemaDoctorCommand extends Command
{
    protected $signature = 'chatom:schema:doctor {--space= : Only this space} {--json : Machine-readable output}';

    protected $description = 'Check the chatom tables, columns, indexes and constraints of every space';

    public function handle(CompiledSchema $schema, SchemaDoctor $doctor, MigrationJournal $journal): int
    {
        $only = $this->option('space');
        $ran = $journal->ran();
        $all = [];

        foreach (array_keys($schema->spaces) as $space) {
            if (is_string($only) && $only !== $space) {
                continue;
            }

            foreach ($doctor->inspect($space, $ran) as $finding) {
                $all[] = ['space' => $space, 'finding' => $finding->line(), 'kind' => $finding->kind];
            }
        }

        if ($this->option('json')) {
            $this->line(json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            foreach ($all as $row) {
                $this->line("[{$row['space']}] {$row['finding']}");
            }

            $this->line('chatom:schema:doctor findings='.count($all));
        }

        return $all === [] ? self::SUCCESS : self::FAILURE;
    }
}
