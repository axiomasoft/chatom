<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Providers;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Testkit\Internal\Actors\TestActor;
use Illuminate\Http\Request;

/** Default actor provider for package tests that use lightweight Actor doubles. */
final readonly class TestActorProvider implements ActorProvider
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
        return array_combine($ids, array_map(static fn (string $id): TestActor => new TestActor($id), $ids));
    }

    public function recognizes(Actor $actor): bool
    {
        return true;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
