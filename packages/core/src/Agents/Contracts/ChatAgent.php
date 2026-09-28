<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Actors\Contracts\Chatable;

/**
 * Marks a Chatable participant as an agent (bot). The handler key routes the
 * agent to its AgentHandler in the registry; the "brains" live in an adapter
 * package, never in the core.
 */
interface ChatAgent extends Chatable
{
    public function handlerKey(): string;
}
