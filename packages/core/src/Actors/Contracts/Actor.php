<?php

declare(strict_types=1);

namespace Chatom\Actors\Contracts;

use Chatom\Attributes\Spi;

/**
 * Anything that can take part in a chat: a user, a bot, a guest. The application implements the three methods on
 * its own model, so chatom never owns the identity layer. There is no default trait on purpose: the display name
 * and avatar live in application columns chatom cannot guess.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface Actor
{
    public function getChatomId(): string|int;

    public function getChatomName(): string;

    public function getChatomAvatar(): ?string;
}
