<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Messages\Data\SendMessageData;

/**
 * Backend-agnostic seam that produces an agent's reply to an incoming message.
 * Returns the reply body, or null to stay silent. Implementations live in an
 * adapter (e.g. botkit) — never in the core.
 */
interface AgentHandler
{
    public function handle(SendMessageData $incoming, string $channelId): ?string;
}
