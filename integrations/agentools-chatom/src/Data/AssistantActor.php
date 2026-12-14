<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use AgenTools\Chatom\Bridge\AgentRouteGuard;
use Chatom\Agents\Contracts\Agent;

final readonly class AssistantActor implements Agent
{
    public function __construct(
        public string $id,
        public string $name,
        private string $handlerKey = AgentRouteGuard::CAPTURE_HANDLER_KEY,
    ) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }

    public function handlerKey(): string
    {
        return $this->handlerKey;
    }
}
