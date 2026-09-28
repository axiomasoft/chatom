<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Chatom\Actors\Contracts\Chatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only actor projection for a committed extension action.
 *
 * Replay calls this instead of {@see ExtensionHandler::handle()} so a retry
 * cannot mutate the child row again. The result is the actor's own view, not
 * the shared aggregate stored on the child row.
 */
interface ProjectsActionState
{
    /**
     * @return array<string, mixed>
     */
    public function projectAction(Model $instance, Chatable $actor): array;
}
