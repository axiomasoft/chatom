<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Actors\Contracts\Actor;
use Chatom\Attributes\Spi;

/**
 * Marks an actor as an agent. The handler key selects the AgentHandler;
 * the agent's behavior lives outside the core.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface Agent extends Actor
{
    public function handlerKey(): string;
}
