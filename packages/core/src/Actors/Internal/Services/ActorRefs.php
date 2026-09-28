<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;

final readonly class ActorRefs
{
    public function __construct(private ActorDirectory $actors) {}

    public function fromStoredId(string|int $id, ?Actor $loaded = null): ActorRef
    {
        if ($loaded instanceof Actor) {
            return $this->actors->refOf($loaded);
        }

        $type = config('chatom.actors.default_type', 'user');

        return ActorRef::of(is_string($type) ? $type : 'user', $id);
    }
}
