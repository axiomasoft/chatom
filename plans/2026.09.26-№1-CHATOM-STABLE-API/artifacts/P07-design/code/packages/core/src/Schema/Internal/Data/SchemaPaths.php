<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Data;

/**
 * Where chatom:schema:sync writes the files of non-default spaces (MigrationSettings->path ?? database/migrations/chatom).
 * The core provider registers the directory with loadMigrationsFrom() so the migrator sees it.
 */
final readonly class SchemaPaths
{
    public function __construct(public string $spaceMigrations) {}
}
