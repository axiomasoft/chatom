<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Models\User;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

final class HeaderActorProvider implements ActorProvider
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

        foreach ($ids as $id) {
            $actor = $this->resolveById($id);

            if ($actor instanceof Actor) {
                $actors[(string) $id] = $actor;
            }
        }

        return $actors;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof User;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return $id === null || $id === '' ? null : $this->resolveById($id);
    }

    public function resolveById(string|int $id): ?Actor
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'name' => 'User '.$id,
        ]);
        $user->exists = true;

        return $user;
    }
}
