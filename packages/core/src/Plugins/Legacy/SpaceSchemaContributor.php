<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Attributes\Spi;
use Chatom\Spaces\Space;

/** @internal Temporary seam; replaced by the plugin registrar. */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface SpaceSchemaContributor
{
    public function create(Space $space): void;

    public function drop(Space $space): void;

    /** @return list<string> */
    public function expectedTables(Space $space): array;

    /** @return list<array{table: string, columns: list<string>, query: string, name?: string}> */
    public function operationalIndexes(Space $space): array;

    public function createsEntity(string $entity): bool;

    public function createEntity(Space $space, string $entity): void;

    public function dropEntity(Space $space, string $entity): void;
}
