<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Messages\Data;

use Carbon\CarbonImmutable;
use Packman\Attributes\Api;
use Chatom\Tests\Fixtures\Api\Spaces\Contracts\SpaceTransactions;
use DateTimeImmutable;
use Illuminate\Support\Collection;
use stdClass;

#[Api(since: '1.0')]
final class ApiUsesSpi
{
    public function tx(): ?SpaceTransactions
    {
        return null;
    }

    /** @return Collection<int, MessageView> */
    public function all(): object
    {
        return new stdClass;
    }

    public function when(): DateTimeImmutable|CarbonImmutable
    {
        return new DateTimeImmutable;
    }
}
