<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\Data\ScopeIdentity;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * One space-resolution path for HTTP and PHP (P03.4). Unknown space ids never
 * fall back to `default`. An omitted selector names the default space explicitly.
 */
final readonly class ScopeResolver
{
    public function __construct(
        private SpaceRegistry $spaces,
        private RuntimeDefinitions $definitions,
    ) {}

    /**
     * Resolve a space id from an untrusted selector. Null/empty means the
     * compiled `default` space, not a missing lookup that silently substitutes.
     *
     * @throws UnknownSpaceException
     */
    public function requireSpace(?string $space): string
    {
        $id = ($space === null || $space === '') ? 'default' : $space;

        if (! $this->spaces->has($id)) {
            throw UnknownSpaceException::forMessage("Unknown chatom space [{$id}].");
        }

        return $id;
    }

    public function space(?string $space): Space
    {
        return $this->spaces->get($this->requireSpace($space));
    }

    /**
     * Storage owner declared by the model; an unknown name fails closed.
     *
     * @throws UnknownSpaceException
     */
    public function spaceIdFromModel(Model $model): string
    {
        $name = method_exists($model, 'chatomSpaceId') ? $model->chatomSpaceId() : 'default';

        if (! is_string($name) || $name === '') {
            $name = 'default';
        }

        return $this->requireSpace($name);
    }

    public function spaceFromModel(Model $model): Space
    {
        return $this->spaces->get($this->spaceIdFromModel($model));
    }

    /**
     * Untrusted HTTP selector. Unknown ids throw before any model lookup.
     *
     * @throws UnknownSpaceException
     */
    public function fromRequest(Request $request): string
    {
        $space = $request->input('space');

        return $this->requireSpace(is_string($space) ? $space : null);
    }

    public function digest(): string
    {
        return $this->definitions->digest;
    }

    /**
     * A distributed cache/rate-limit key that cannot collide across space or
     * definition generation.
     */
    public function cacheKey(string $namespace, string $spaceId, string ...$parts): string
    {
        return implode(':', [
            'chatom',
            $namespace,
            $this->digest(),
            $this->requireSpace($spaceId),
            ...$parts,
        ]);
    }

    public function identity(string $spaceId, ActorRef $actorId, ?string $channelId = null, ?string $objectId = null): ScopeIdentity
    {
        return new ScopeIdentity(
            spaceId: $this->requireSpace($spaceId),
            actorId: (string) $actorId,
            definitionDigest: $this->digest(),
            channelId: $channelId,
            objectId: $objectId,
        );
    }
}
