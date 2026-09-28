<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Providers;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;

final readonly class EloquentUserProvider implements ActorProvider
{
    public function __construct(private AuthFactory $auth) {}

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
        $model = config('chatom.actors.user_model') ?? config('auth.providers.users.model');

        if (! is_string($model) || $model === '' || ! class_exists($model)) {
            return [];
        }

        $resolved = [];
        foreach ($model::query()->findMany($ids) as $actor) {
            if ($actor instanceof Actor) {
                $resolved[(string) $actor->getChatomId()] = $actor;
            }
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        $model = config('chatom.actors.user_model') ?? config('auth.providers.users.model');

        return is_string($model) && $model !== '' && $actor instanceof $model;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $actor = $this->auth->guard()->user();

        return $actor instanceof Actor && $this->recognizes($actor) ? $actor : null;
    }
}
