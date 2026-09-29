<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Messages\Models\Message;

/**
 * Command describing a community flag on a forum post: the post, the reporting member
 * and the free-text reason. The single input shape for FlagPostAction — built by the
 * controller from the resolved + authorized message and validated request, never a
 * Request itself.
 */
final readonly class FlagPostCommand
{
    public function __construct(
        public Message $message,
        public Actor $flagger,
        public string $reason,
    ) {}
}
