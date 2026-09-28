<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Http\Middleware;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Chatom\Actors\Internal\Http\Resolvers\AuthUserResolver;
use Chatom\Configuration\Config;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the acting Chatable for every protected chatom route and stashes it in
 * the `chatom_user` request attribute, where the controllers read it. Resolution
 * goes through the configured UserResolver (chatom.user.resolver) or the default
 * AuthUserResolver. On a protected route an unresolved actor is a hard 401 — the
 * access layer never falls through to a null sender.
 */
final readonly class ResolveChatomUser
{
    public const string ATTRIBUTE = 'chatom_user';

    public function __construct(
        private Container $container,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $this->resolver()->resolveFromRequest($request);

        if (! $actor instanceof Chatable) {
            return new JsonResponse(
                data: ['error' => 'unauthenticated', 'message' => 'No chatom actor could be resolved for this request.'],
                status: Response::HTTP_UNAUTHORIZED,
            );
        }

        $request->attributes->set(self::ATTRIBUTE, $actor);

        return $next($request);
    }

    /**
     * The configured UserResolver, or the default AuthUserResolver.
     */
    private function resolver(): UserResolver
    {
        $resolver = Config::userResolver();

        if ($resolver === null) {
            return $this->container->make(AuthUserResolver::class);
        }

        return $this->container->make($resolver);
    }
}
