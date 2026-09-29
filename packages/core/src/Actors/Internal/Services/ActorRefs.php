<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Settings\ActorSettings;

final readonly class ActorRefs
{
    public function __construct(private ActorDirectory $actors, private ActorSettings $settings) {}

    public function fromStoredId(string|int $id, ?Actor $loaded = null): ActorRef
    {
        if ($loaded instanceof Actor) {
            return $this->actors->refOf($loaded);
        }

        $type = $this->settings->defaultType;

        return ActorRef::of($type, $id);
    }
}
