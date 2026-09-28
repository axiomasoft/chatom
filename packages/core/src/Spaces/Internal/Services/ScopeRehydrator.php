<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Internal\Http\Resolvers\AuthActorProvider;
use Chatom\Configuration\Config;
use Chatom\Spaces\Data\RestoredScope;
use Chatom\Spaces\Data\ScopeIdentity;
use Chatom\Spaces\Exceptions\StaleScopeException;
use Chatom\Spaces\ScopeResolver;
use Illuminate\Contracts\Container\Container;

/**
 * Reloads a serialized scope on a worker. Compares the definition digest, then
 * resolves space and actor from authoritative registries — never from Request
 * or leftover container bindings (P03.4).
 */
final readonly class ScopeRehydrator
{
    public function __construct(
        private ScopeResolver $scopes,
        private Container $container,
    ) {}

    public function restore(ScopeIdentity $scope): RestoredScope
    {
        if ($scope->definitionDigest !== $this->scopes->digest()) {
            throw StaleScopeException::forMessage(
                'Serialized chatom scope does not match the compiled definition digest.',
            );
        }

        $space = $this->scopes->space($scope->spaceId);
        $actor = $this->actor($scope->actorId);

        return new RestoredScope(
            identity: new ScopeIdentity(
                spaceId: $space->getId(),
                actorId: (string) $actor->getChatomId(),
                definitionDigest: $this->scopes->digest(),
                channelId: $scope->channelId,
                objectId: $scope->objectId,
            ),
            space: $space,
            actor: $actor,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function restoreFromArray(array $payload): RestoredScope
    {
        return $this->restore(ScopeIdentity::fromArray($payload));
    }

    private function actor(string $actorId): Actor
    {
        $resolver = $this->actorProvider();
        $actor = $resolver->resolveById($actorId);

        if (! $actor instanceof Actor) {
            throw StaleScopeException::forMessage("Unknown chatom actor [{$actorId}].");
        }

        return $actor;
    }

    private function actorProvider(): ActorProvider
    {
        $class = Config::actorProvider();

        if ($class === null) {
            return $this->container->make(AuthActorProvider::class);
        }

        return $this->container->make($class);
    }
}
