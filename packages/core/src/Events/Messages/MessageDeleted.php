<?php

declare(strict_types=1);

namespace Chatom\Events\Messages;

use Chatom\Contracts\Chatable;
use Chatom\Enums\Messages\DeleteScope;
use Chatom\Models\Messages\Message;

/**
 * The fact that a message was deleted. Carries the (soft-deleted) Message, the
 * actor who deleted it and the scope (self-only vs everyone) so listeners can
 * fan out the removal to the right audience.
 */
final class MessageDeleted
{
    public function __construct(
        public readonly Message $message,
        public readonly Chatable $actor,
        public readonly DeleteScope $scope,
    ) {}
}
