<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Testkit\Internal\Actors\TestActor;
use Illuminate\Http\Request;

final class MatrixActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function recognizes(Actor $actor): bool
    {
        return true;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn ($id) => new TestActor($id), $ids));
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new TestActor($id) : null;
    }
}
