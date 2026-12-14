<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Documents\Data\MessageDocument;

final class MatrixAgentHandler implements DurableAgentHandler
{
    public int $calls = 0;

    public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void
    {
        $this->calls++;
        $reply->send('answer', MessageDocument::fromPlainText('Matrix reply'));
    }
}
