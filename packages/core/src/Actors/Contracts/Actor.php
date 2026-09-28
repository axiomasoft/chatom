<?php

declare(strict_types=1);

namespace Chatom\Actors\Contracts;

use Chatom\Attributes\Spi;

/**
 * Anything that can take part in a chat — a user, a bot, a guest. Consumers
 * implement this on their own model (the InteractsWithChatom trait provides a
 * default implementation) so chatom never owns the identity layer.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface Actor
{
    public function getChatomId(): string|int;

    public function getChatomName(): string;

    public function getChatomAvatar(): ?string;
}
