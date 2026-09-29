<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Console;

use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\Services\SpaceMigrationGenerator;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Generates the per-space chat table migration for a registered space (F9). It
 * resolves the space from the registry and delegates the real file generation to
 * SpaceMigrationGenerator; a prefix-less default-style space and an unknown space
 * are both rejected with a friendly message.
 */
final class SpaceMigrationsCommand extends Command
{
    protected $signature = 'chatom:space:migrations {name : The registered space id} {--force : Overwrite an existing generated migration}';

    protected $description = 'Generate the per-space chat table migration for a registered chatom space';

    public function handle(SpaceRegistry $registry, SpaceMigrationGenerator $generator): int
    {
        /** @var string $name */
        $name = $this->argument('name');

        try {
            $space = $registry->get($name);
        } catch (UnknownSpaceException $exception) {
            $this->components->error($exception->getMessage());
            $this->line('Register its provider FQCN in config(\'chatom.spaces\') first, then re-run.');

            return self::FAILURE;
        }

        try {
            $path = $generator->generate(space: $space, force: (bool) $this->option('force'));
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Generated per-space migration for [{$name}].");
        $this->components->twoColumnDetail('Migration', $path);
        $this->line('Run <info>php artisan migrate</info> to create the tables.');

        return self::SUCCESS;
    }
}
