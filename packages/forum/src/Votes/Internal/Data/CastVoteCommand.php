<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;

/**
 * Command describing a vote cast on a forum post: the post, its channel, the voter and
 * the signed value (+1 up, -1 down, 0 clear). The single input of the forum.cast-vote
 * operation — built by the controller from the resolved message + channel + validated
 * request, never a Request itself.
 *
 * The voter is a Actor object (not an id) so the stages read its key directly; the
 * message and channel are already-resolved models, so the stages never re-query them.
 */
final readonly class CastVoteCommand
{
    public function __construct(
        public Message $message,
        public Channel $channel,
        public Actor $voter,
        public int $value,
    ) {}
}
