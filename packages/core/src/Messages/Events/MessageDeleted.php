<?php

declare(strict_types=1);

namespace Chatom\Messages\Events;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Models\Message;

/**
 * The fact that a message was deleted. Carries the (soft-deleted) Message, the
 * actor who deleted it and the scope (self-only vs everyone) so listeners can
 * fan out the removal to the right audience.
 */
final readonly class MessageDeleted
{
    public function __construct(
        public Message $message,
        public Chatable $actor,
        public DeleteScope $scope,
    ) {}
}
