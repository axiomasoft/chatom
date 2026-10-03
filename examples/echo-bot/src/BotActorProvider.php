<?php

declare(strict_types=1);

namespace Acme\EchoBot;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

final readonly class BotActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'bot';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function resolveMany(array $ids): array
    {
        $actors = [];
        foreach (Bot::query()->whereKey($ids)->get() as $bot) {
            $actors[(string) $bot->getKey()] = $bot;
        }

        return $actors;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof Bot;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
