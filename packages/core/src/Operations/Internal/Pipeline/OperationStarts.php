<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Chatom\Spaces\Space;
use Illuminate\Support\Str;

final readonly class OperationStarts
{
    public function __construct(private ActorDirectory $actors, private CapabilityRegistry $capabilities) {}

    public function for(string $operation, Space $space, Actor|ActorRef $actor, OperationCommand $command, ?string $channelType = null): OperationStart
    {
        $ref = $actor instanceof ActorRef ? $actor : $this->actors->refOf($actor);
        $state = $this->capabilities->forSpace($space->getId());

        return new OperationStart(
            operation: $operation,
            operationId: (string) Str::uuid7(),
            space: $space->spaceId(),
            connection: $space->connectionName(),
            actor: $ref,
            origin: $this->actors->kindOf($ref),
            command: $command,
            channelType: $channelType,
            capabilities: array_values(array_map(
                static fn (Capability $capability): string => $capability->value,
                array_filter(Capability::cases(), $state->allowsWrite(...)),
            )),
        );
    }
}
