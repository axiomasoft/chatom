<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;

final readonly class NodeActionInput implements OperationCommand
{
    /** @param scalar|array<array-key, mixed>|null $value */
    public function __construct(public string $messageId, public string $channelId, public string $space, public string $instanceId, public string $actionId, public mixed $value, public Actor $actor, public ?string $idempotencyKey = null) {}

    public function targetSpace(): string
    {
        return $this->space;
    }
}
