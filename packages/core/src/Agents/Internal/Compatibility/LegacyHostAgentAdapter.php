<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Compatibility;

use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Internal\Services\MessageAgentReply;
use Chatom\Messages\Contracts\Messages;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Internal;

/** Explicit host-only deprecated ABI bridge; it never stages or executes required work. */
#[Internal]
final readonly class LegacyHostAgentAdapter
{
    public function __construct(private Container $container, private Messages $messages) {}

    /** @return class-string */
    public static function contract(): string
    {
        return AgentHandler::class;
    }

    public function handle(AgentDefinition $definition, AgentTrigger $trigger, string $handlerKey): void
    {
        if ($definition->durable) {
            throw new LogicException('DURABLE_AGENT_HANDLER_REQUIRED');
        }
        $handler = Values::makeAs($this->container, $definition->handler, AgentHandler::class);

        if ($handler->key() === $handlerKey) {
            $handler->handle($trigger, new MessageAgentReply($this->messages, $trigger));
        }
    }
}
