<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Console;

use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Console\Command;

/**
 * Drops one component's tables in one space by running its steps' down() in reverse and removing their journal rows.
 * Destroys data: refused in production without --force, asks for confirmation interactively, refused while a
 * dependent component is applied.
 */
final class SchemaUninstallCommand extends Command
{
    protected $signature = 'chatom:schema:uninstall {--space= : Space id} {--component= : Component id} {--force : Required in production and non-interactive runs}';

    protected $description = 'Remove the tables of one chatom schema component from one space (destroys its data)';

    public function handle(CompiledSchema $schema, SchemaDoctor $doctor, SchemaStepRunner $runner, MigrationJournal $journal): int
    {
        $space = (string) $this->option('space');
        $component = (string) $this->option('component');

        try {
            $steps = $doctor->uninstallPlan($space, $component, $journal->ran());
        } catch (SchemaStateException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($steps === []) {
            $this->components->info("Component [{$component}] has no applied steps in space [{$space}].");

            return self::SUCCESS;
        }

        $forced = (bool) $this->option('force');

        if (! $forced && ($this->laravel->environment('production') || ! $this->input->isInteractive())) {
            $this->components->error('Uninstall destroys data: pass --force.');

            return self::FAILURE;
        }

        if (! $forced && ! $this->confirm("Drop the [{$component}] tables of space [{$space}] and their data?")) {
            return self::FAILURE;
        }

        $connection = $runner->connection($schema->space($space) ?? throw SchemaStateException::unknownSpace($space, 'uninstall'));

        foreach ($steps as $step) {
            $down = static fn () => $runner->down($step->space, $step->component, $step->step);
            $connection->getSchemaGrammar()->supportsSchemaTransactions() ? $connection->transaction($down) : $down();
            $journal->forget($step->migration);
            $this->components->twoColumnDetail('rolled back', $step->migration);
        }

        return self::SUCCESS;
    }
}
