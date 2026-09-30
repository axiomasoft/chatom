<?php

declare(strict_types=1);

namespace Chatom\Members\Pipeline;

use Chatom\Attributes\Spi;

#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class BootstrappedMembers
{
    /** @param list<MembershipMutation> $members */
    public function __construct(public array $members) {}
}
