<?php

declare(strict_types=1);

namespace Acme\EchoBot\Tests\Support;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

final readonly class UserActorProvider implements ActorProvider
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
        $actors = [];
        foreach (User::query()->whereKey($ids)->get() as $bot) {
            $actors[(string) $bot->getKey()] = $bot;
        }

        return $actors;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof User;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
