<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Attributes\Spi;

#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface TriggerPolicy
{
    public function shouldTrigger(AgentTrigger $trigger): bool;
}
