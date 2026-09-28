<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Http\Resolvers;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Chatom\Configuration\Config;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;

/**
 * The default UserResolver: chatom never owns authentication, so out of the box
 * the acting Chatable is simply the guard's authenticated user when it implements
 * Chatable, and a by-id lookup goes through the configured Chatable model. A
 * consumer with a custom auth layer binds its own UserResolver via
 * chatom.user.resolver instead.
 */
final readonly class AuthUserResolver implements UserResolver
{
    public function __construct(
        private AuthFactory $auth,
    ) {}

    public function resolveFromRequest(Request $request): ?Chatable
    {
        $user = $this->auth->guard()->user();

        return $user instanceof Chatable ? $user : null;
    }

    public function resolveById(string|int $id): ?Chatable
    {
        $model = Config::userModel();

        if ($model === null) {
            return null;
        }

        $resolved = $model::query()->find($id);

        return $resolved instanceof Chatable ? $resolved : null;
    }
}
