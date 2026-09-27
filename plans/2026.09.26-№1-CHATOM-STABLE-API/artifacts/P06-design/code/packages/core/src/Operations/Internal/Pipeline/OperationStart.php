<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Chatom\Spaces\Data\SpaceId;

/**
 * Everything the runner needs to start one operation; built by the calling service.
 */
final readonly class OperationStart
{
    /** @param  list<string>  $capabilities  capabilities enabled for writes in the space */
    public function __construct(
        public string $operation,
        public string $operationId,
        public SpaceId $space,
        public string $connection,
        public ActorRef $actor,
        public ActorKind $origin,
        public OperationCommand $command,
        public ?string $channelType = null,
        public array $capabilities = [],
    ) {}
}
