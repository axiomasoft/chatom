<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Support;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

final class BadgeActors implements ActorProvider
{
    public function type(): string
    {
        return 'badge_user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        $actors = [];
        foreach ($ids as $id) {
            $actors[$id] = new BadgeActor($id);
        }

        return $actors;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof BadgeActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Badge-Actor');

        return is_string($id) ? new BadgeActor($id) : null;
    }
}
