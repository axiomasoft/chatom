<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Models\User;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Illuminate\Http\Request;

final class HeaderActorProvider implements ActorProvider
{
    public function resolveFromRequest(Request $request): ?Actor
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
