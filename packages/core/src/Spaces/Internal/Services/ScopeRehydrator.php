<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Chatom\Spaces\Exceptions\StaleScopeException;
use Chatom\Spaces\Internal\Data\RestoredScope;
use Chatom\Spaces\Internal\Data\ScopeIdentity;
use Chatom\Spaces\Internal\ScopeResolver;
use Throwable;

/**
 * Reloads a serialized scope on a worker. Compares the definition digest, then
 * resolves space and actor from authoritative registries — never from Request
 * or leftover container bindings (P03.4).
 */
final readonly class ScopeRehydrator
{
    public function __construct(
        private ActorSettings $settings,
        private ScopeResolver $scopes,
        private ActorDirectory $actors,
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
        $type = $this->settings->defaultType;

        try {
            return $this->actors->resolve(ActorRef::of($type, $actorId));
        } catch (Throwable) {
            throw StaleScopeException::forMessage("Unknown chatom actor [{$actorId}].");
        }
    }
}
