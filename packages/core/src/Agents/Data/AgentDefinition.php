<?php

declare(strict_types=1);

namespace Chatom\Agents\Data;

use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AgentDefinition
{
    /**
     * @param  class-string<AgentHandler>  $handler
     * @param  class-string<TriggerPolicy>  $trigger
     * @param  list<string>  $allowedAgentOrigins  actor types whose agent messages may trigger this definition
     */
    public function __construct(
        public string $actorType,
        public string $handler,
        public string $trigger,
        public int $maxDepth = 3,
        public array $allowedAgentOrigins = [],
    ) {}
}
