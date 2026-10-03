<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

use Chatom\Messages\Models\Message;

/** Blackboard fact: the post a hide or restore operation left behind (the space's own message model). */
final readonly class ModeratedPost
{
    public function __construct(public Message $message) {}
}
