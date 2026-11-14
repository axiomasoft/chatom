<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;

/** Source probe: a typed port return must not hide a foreign read. Never executed. */
final readonly class TypedSpaceConnection
{
    public function __construct(private SpaceTransactions $transactions) {}

    public function count(Space $space): int
    {
        return $this->transactions->connection($space->spaceId())->table($space->table('messages'))->count();
    }
}
