<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

/**
 * Scope of a message deletion: hide it only for the actor, or remove it for
 * every member of the channel.
 */
enum DeleteScope: string
{
    case SelfOnly = 'self';
    case Everyone = 'everyone';
}
