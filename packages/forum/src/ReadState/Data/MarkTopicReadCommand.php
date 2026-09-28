<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Data;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Channels\Models\Channel;

/**
 * Command describing a read-watermark advance on a topic: the topic channel, the
 * reader and the target position — EITHER an explicit post_number OR a message_id to
 * resolve to its ordinal within the topic (exactly one is set). The single input shape
 * for MarkTopicReadAction — built by the controller from the resolved channel +
 * validated request, never a Request itself.
 *
 * The reader is a Chatable object (not an id) so the Action reads its key directly; the
 * channel is the already-resolved, already-authorized Channel, so the Action never
 * re-queries it. When $messageId is set the Action resolves it to a post ordinal
 * (space-aware) and rejects a message not in the topic (422).
 */
final readonly class MarkTopicReadCommand
{
    public function __construct(
        public Channel $channel,
        public Chatable $reader,
        public ?int $postNumber = null,
        public ?string $messageId = null,
    ) {}
}
