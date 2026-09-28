<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Http\Resolvers;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Configuration\Config;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;

/**
 * The default ActorProvider: chatom never owns authentication, so out of the box
 * the acting Actor is simply the guard's authenticated user when it implements
 * Actor, and a by-id lookup goes through the configured Actor model. A
 * consumer with a custom auth layer binds its own ActorProvider via
 * chatom.user.resolver instead.
 */
final readonly class AuthActorProvider implements ActorProvider
{
    public function __construct(
        private AuthFactory $auth,
    ) {}

    public function resolveFromRequest(Request $request): ?Actor
    {
        $user = $this->auth->guard()->user();

        return $user instanceof Actor ? $user : null;
    }

    public function resolveById(string|int $id): ?Actor
    {
        $model = Config::userModel();

        if ($model === null) {
            return null;
        }

        $resolved = $model::query()->find($id);

        return $resolved instanceof Actor ? $resolved : null;
    }
}
