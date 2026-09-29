<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Configuration\Internal\Settings\MigrationSettings;
use Chatom\Spaces\Space;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Generates the real, timestamped migration file that first installs a space's
 * per-space tables (F9). It reimplements the MigrationCreator contract rather
 * than extending GeneratorCommand (which cannot emit a timestamped name): stub
 * -> placeholder substitution -> timestamped filename -> write via Filesystem.
 *
 * The generated file is intentionally thin and git-visible: it resolves the
 * space from the registry at migration time and delegates the column definitions
 * to SpaceTablesBuilder, so it can never drift from the shared schema. Schema
 * EVOLUTION is a separate concern handled by versioned delta migrations, not by
 * regenerating this file.
 */
final readonly class SpaceMigrationGenerator
{
    public function __construct(
        private MigrationSettings $migrations,
        private Filesystem $files,
    ) {}

    /**
     * Generate the per-space migration file and return its absolute path. A
     * prefix-less default-style space is rejected: the default space ships with
     * the base migrations and needs no generated file. When several files are
     * generated in one run, a single base timestamp plus a per-file offset keeps
     * names collision-free.
     *
     * @throws InvalidArgumentException when the space has no per-space tables, or
     *                                  when a migration for it already exists and
     *                                  $force is false.
     */
    public function generate(Space $space, bool $force = false, int $offset = 0): string
    {
        $prefix = $this->prefixFor(space: $space);

        $name = "create_{$prefix}_chat_tables";
        $path = $this->path();

        if (! $force && $this->migrationExists(name: $name, path: $path)) {
            throw new InvalidArgumentException(
                "A migration [{$name}] for chatom space [{$space->getId()}] already exists. Pass force to overwrite.",
            );
        }

        $this->files->ensureDirectoryExists($path);

        $file = $path.DIRECTORY_SEPARATOR.$this->timestamp(offset: $offset)."_{$name}.php";

        $this->files->put($file, $this->render(space: $space, prefix: $prefix));

        return $file;
    }

    /**
     * The filename prefix for the space's tables. An explicit prefix wins; else a
     * table map's channels entry is reduced to its "{prefix}_channels" stem; else
     * the space id. Falls back to a sanitised token so the filename is always
     * valid.
     */
    private function prefixFor(Space $space): string
    {
        if (! $space->hasOwnTables()) {
            throw new InvalidArgumentException(
                "Chatom space [{$space->getId()}] writes to the shared default-space schema and needs no generated migration. ".
                'Give it a tablePrefix() or a tables() map to generate per-space tables.',
            );
        }

        $prefix = $space->tablePrefixValue()
            ?? Str::beforeLast($space->table('channels'), '_channels');

        return Str::snake($prefix);
    }

    private function render(Space $space, string $prefix): string
    {
        $stub = $this->files->get($this->stubPath());

        return str_replace(
            ['{{ space }}', '{{ prefix }}'],
            [$space->getId(), $prefix],
            $stub,
        );
    }

    /**
     * Whether a migration with this name already exists in the output path,
     * matching MigrationCreator's name-collision check (ignoring the timestamp).
     */
    private function migrationExists(string $name, string $path): bool
    {
        foreach ($this->files->glob($path.DIRECTORY_SEPARATOR.'*.php') as $existing) {
            if (str_ends_with(basename($existing, '.php'), "_{$name}")) {
                return true;
            }
        }

        return false;
    }

    private function timestamp(int $offset): string
    {
        return Carbon::now()->addSeconds($offset)->format('Y_m_d_His');
    }

    private function path(): string
    {
        return $this->migrations->path ?? database_path('migrations');
    }

    private function stubPath(): string
    {
        return __DIR__.'/../../../../stubs/space/space-migration.stub';
    }
}
