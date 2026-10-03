<?php

declare(strict_types=1);

namespace Acme\EchoBot;

use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentReply;
use Chatom\Agents\Contracts\AgentTrigger;

final readonly class EchoHandler implements AgentHandler
{
    public function key(): string
    {
        return 'echo';
    }

    public function handle(AgentTrigger $trigger, AgentReply $reply): void
    {
        $reply->send('echo: '.$trigger->message->body);
    }
}
