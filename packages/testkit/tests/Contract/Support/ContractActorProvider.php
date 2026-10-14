<?php

declare(strict_types=1);

namespace Chatom\Testkit\Tests\Contract\Support;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Illuminate\Http\Request;

/** Resolves the caller from the `X-Contract-Actor` header. */
final readonly class ContractActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        return (new TestActorProvider)->resolveMany($ids);
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof TestActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Contract-Actor');

        return is_string($id) && $id !== '' ? new TestActor($id) : null;
    }
}
