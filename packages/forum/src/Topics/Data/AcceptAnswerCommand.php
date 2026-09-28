<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Data;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Models\Message;

/**
 * Command describing an accepted-answer stamp: the topic, the post to mark as its
 * answer and the acting member. The single input shape for AcceptAnswerAction — built
 * by the controller from the resolved topic + message + acting Chatable, never a
 * Request itself.
 *
 * Both the topic and the message are already-resolved models (the controller resolved
 * and authorized them), so the Action never re-queries them; the acceptor is a Chatable
 * object so the Action reads its key directly for accepted_by_member_id.
 */
final readonly class AcceptAnswerCommand
{
    public function __construct(
        public ForumTopic $topic,
        public Message $message,
        public Chatable $acceptor,
    ) {}
}
