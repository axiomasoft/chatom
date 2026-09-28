<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Http\Middleware;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Internal\Http\Resolvers\AuthActorProvider;
use Chatom\Configuration\Config;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the acting Actor for every protected chatom route and stashes it in
 * the `chatom_user` request attribute, where the controllers read it. Resolution
 * goes through the configured ActorProvider (chatom.user.resolver) or the default
 * AuthActorProvider. On a protected route an unresolved actor is a hard 401 — the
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

        if (! $actor instanceof Actor) {
            return new JsonResponse(
                data: ['error' => 'unauthenticated', 'message' => 'No chatom actor could be resolved for this request.'],
                status: Response::HTTP_UNAUTHORIZED,
            );
        }

        $request->attributes->set(self::ATTRIBUTE, $actor);

        return $next($request);
    }

    /**
     * The configured ActorProvider, or the default AuthActorProvider.
     */
    private function resolver(): ActorProvider
    {
        $resolver = Config::actorProvider();

        if ($resolver === null) {
            return $this->container->make(AuthActorProvider::class);
        }

        return $this->container->make($resolver);
    }
}
