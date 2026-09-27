<?php

declare(strict_types=1);

namespace Chatom\Actors\Contracts;

use Chatom\Actors\Enums\ActorKind;
use Chatom\Attributes\Spi;
use Illuminate\Http\Request;

/**
 * One actor type (PLAN2.D31): `user`, `bot`, … Each type lives in its own table/model; ids may collide across
 * types. Registered in chatom.actors.providers; an unknown type is a configuration error at boot.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface ActorProvider
{
    /** Stable alias stored in <role>_type columns and on the wire (never a FQCN). */
    public function type(): string;

    public function kind(): ActorKind;

    /**
     * Batch hydration; ids that do not resolve are omitted.
     *
     * @param  list<string>  $ids
     * @return array<string, Actor> id => actor
     */
    public function resolveMany(array $ids): array;

    /** Whether $actor is an instance of this type (maps a model back to its ActorRef). */
    public function recognizes(Actor $actor): bool;

    /** Authenticated actor of this type for the request, or null when the request is not this type's. */
    public function fromRequest(Request $request): ?Actor;
}
