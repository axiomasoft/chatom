<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentReply;
use Chatom\Agents\Contracts\AgentTrigger;

final class MatrixAgentHandler implements AgentHandler
{
    public int $calls = 0;

    public function key(): string
    {
        return 'matrix';
    }

    public function handle(AgentTrigger $trigger, AgentReply $reply): void
    {
        $this->calls++;
        $reply->send('Matrix reply');
    }
}
