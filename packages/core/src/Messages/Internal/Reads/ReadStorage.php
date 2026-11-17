<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Owner-local queries, never returned by the public ports. */
#[Internal]
final readonly class ReadStorage
{
    public function __construct(public SpaceDefinitions $spaces, public SpaceTransactions $transactions) {}

    public function query(SpaceId $space, string $table, ?string $alias = null): Builder
    {
        $name = $this->spaces->get($space)->table($table);

        return $this->transactions->connection($space)->table($name.($alias === null ? '' : ' as '.$alias));
    }

    public function assertConnection(Builder $query, SpaceId $space): void
    {
        if ($query->getConnection() !== $this->transactions->connection($space)) {
            throw new InvalidArgumentException('Read query must use the exact space connection.');
        }
    }
}
