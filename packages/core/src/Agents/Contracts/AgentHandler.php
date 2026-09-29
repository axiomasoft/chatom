<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Attributes\Spi;

/**
 * Produces an agent's reply to an incoming message. Implementations live
 * outside the core. A silent handler returns without calling the reply port.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface AgentHandler
{
    public function key(): string;

    public function handle(AgentTrigger $trigger, AgentReply $reply): void;
}
