<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Spaces\Panel;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface PanelSchemaContributor
{
    public function create(Panel $panel): void;

    public function drop(Panel $panel): void;

    /** @return list<string> */
    public function expectedTables(Panel $panel): array;

    /** @return list<array{table: string, columns: list<string>, query: string, name?: string}> */
    public function operationalIndexes(Panel $panel): array;

    public function createsEntity(string $entity): bool;

    public function createEntity(Panel $panel, string $entity): void;

    public function dropEntity(Panel $panel, string $entity): void;
}
