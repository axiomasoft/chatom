<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Chatom\Actors\Contracts\Actor;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Read-only actor projection for a committed action.
 *
 * Replay calls this instead of {@see ExtensionHandler::handle()} so a retry
 * cannot mutate the child row again. The result is the actor's own view, not
 * the shared aggregate stored on the child row.
 *
 * @deprecated External-host legacy projection. New owners use ExtensionHandlerV2::projectAction.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProjectsActionState
{
    /**
     * @return array<string, mixed>
     */
    public function projectAction(Model $instance, Actor $actor): array;
}
