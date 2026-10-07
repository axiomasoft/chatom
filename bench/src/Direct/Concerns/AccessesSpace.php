<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Concerns;

use Chatom\Bench\Dataset\Names;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Connection;

/** Input preparation and queue measurements may use SQL on the first space; the measured calls never do. */
trait AccessesSpace
{
    private function db(): Connection
    {
        return resolve(SpaceTransactions::class)->connection(SpaceId::from(Names::SPACE_A));
    }

    private function table(string $entity): string
    {
        return resolve(SpaceDefinitions::class)->get(SpaceId::from(Names::SPACE_A))->table($entity);
    }
}
