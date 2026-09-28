<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Console;

use Chatom\Spaces\Exceptions\UnknownPanelException;
use Chatom\Spaces\Internal\Services\PanelMigrationGenerator;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Generates the per-panel chat table migration for a registered panel (F9). It
 * resolves the panel from the registry and delegates the real file generation to
 * PanelMigrationGenerator; a prefix-less default-style panel and an unknown panel
 * are both rejected with a friendly message.
 */
final class PanelMigrationsCommand extends Command
{
    protected $signature = 'chatom:panel:migrations {name : The registered panel id} {--force : Overwrite an existing generated migration}';

    protected $description = 'Generate the per-panel chat table migration for a registered chatom panel';

    public function handle(PanelRegistry $registry, PanelMigrationGenerator $generator): int
    {
        /** @var string $name */
        $name = $this->argument('name');

        try {
            $panel = $registry->get($name);
        } catch (UnknownPanelException $exception) {
            $this->components->error($exception->getMessage());
            $this->line('Register its provider FQCN in config(\'chatom.panels\') first, then re-run.');

            return self::FAILURE;
        }

        try {
            $path = $generator->generate(panel: $panel, force: (bool) $this->option('force'));
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Generated per-panel migration for [{$name}].");
        $this->components->twoColumnDetail('Migration', $path);
        $this->line('Run <info>php artisan migrate</info> to create the tables.');

        return self::SUCCESS;
    }
}
