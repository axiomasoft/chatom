<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Models\User;
use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Illuminate\Http\Request;

final class HeaderUserResolver implements UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable
    {
        $id = $request->header('X-Chatom-Actor');

        return $id === null || $id === '' ? null : $this->resolveById($id);
    }

    public function resolveById(string|int $id): ?Chatable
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
