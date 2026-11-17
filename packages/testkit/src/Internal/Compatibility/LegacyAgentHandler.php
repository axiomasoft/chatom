<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Compatibility;

use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentReply;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Plugins\Contracts\GraphView;
use LogicException;
use Packman\Attributes\Internal;

/** Exercises the retained best-effort host ABI; durable scenarios use the durable handler contracts. */
#[Internal]
final class LegacyAgentHandler implements AgentHandler
{
    /** @var list<string> */
    public array $keys = [];

    public function __construct(private readonly ?AgentHandler $inner = null) {}

    /** @return class-string<AgentHandler> */
    public static function contract(): string
    {
        return AgentHandler::class;
    }

    /** @return class-string<AgentHandler> */
    public static function forType(GraphView $graph, string $actorType): string
    {
        $class = $graph->agents[$actorType]->handler;

        if (! is_a($class, AgentHandler::class, true)) {
            throw new LogicException('LEGACY_AGENT_HANDLER_REQUIRED');
        }

        return $class;
    }

    public function key(): string
    {
        return $this->inner?->key() ?? 'echo';
    }

    public function handle(AgentTrigger $trigger, AgentReply $reply): void
    {
        if ($this->inner instanceof AgentHandler) {
            $this->keys[] = $trigger->invocationKey();
            $this->inner->handle($trigger, $reply);

            return;
        }
        $id = $reply->draft('thinking');
        $reply->revise($id, 'finished');
        $reply->send('second');
    }
}
