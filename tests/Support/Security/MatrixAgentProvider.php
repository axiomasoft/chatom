<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

final class MatrixAgentProvider implements ActorProvider
{
    public function type(): string
    {
        return 'matrixbot';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof MatrixAgent;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn ($id) => new MatrixAgent($id), $ids));
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
