<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Messages\Models\Message;

/**
 * Command describing a moderator HIDE of a forum post: the post, the acting moderator
 * and the optional coded reason + free-text note the audit row records. The single
 * input shape for HidePostAction — built by the controller from the resolved +
 * authorized message and validated request, never a Request itself.
 */
final readonly class HidePostCommand
{
    public function __construct(
        public Message $message,
        public Actor $actor,
        public int $expectedRevision,
        public ?string $reasonCode = null,
        public ?string $note = null,
    ) {}
}
