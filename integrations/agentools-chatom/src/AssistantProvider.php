<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Data\AssistantActor;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

final readonly class AssistantProvider implements ActorProvider
{
    public const string TYPE = 'agentools';

    public function __construct(private AssistantDirectory $assistants) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function resolveMany(array $ids): array
    {
        return $this->assistants->resolveMany($ids);
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof AssistantActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null; // A client header/attrs cannot authenticate as an assistant.
    }
}
