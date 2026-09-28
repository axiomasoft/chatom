<?php

declare(strict_types=1);

namespace Chatom\Actors\Contracts;

/**
 * Anything that can take part in a chat — a user, a bot, a guest. Consumers
 * implement this on their own model (the InteractsWithChatom trait provides a
 * default implementation) so chatom never owns the identity layer.
 */
interface Chatable
{
    public function getChatomId(): string|int;

    public function getChatomName(): string;

    public function getChatomAvatar(): ?string;
}
