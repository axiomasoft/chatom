<?php

declare(strict_types=1);

namespace Chatom\Bench\Http;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

/** Header-driven actor: `X-Bench-Actor: <actor-ref id>` is the whole authentication of the bench stand. */
final class BenchActorProvider implements ActorProvider
{
    public const string HEADER = 'X-Bench-Actor';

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
        $actors = [];

        foreach ($ids as $id) {
            $actors[(string) $id] = new BenchActor((string) $id);
        }

        return $actors;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof BenchActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header(self::HEADER);

        return is_string($id) && $id !== '' ? new BenchActor($id) : null;
    }
}
