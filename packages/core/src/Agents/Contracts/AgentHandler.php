<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Produces an agent's reply to an incoming message. Implementations live
 * outside the core. A silent handler returns without calling the reply port.
 *
 * @deprecated Host-only best-effort compatibility. Opt in to DurableAgentHandler
 * with a durable AgentDefinition for recoverable invocation and semantic replies.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AgentHandler
{
    public function key(): string;

    public function handle(AgentTrigger $trigger, AgentReply $reply): void;
}
