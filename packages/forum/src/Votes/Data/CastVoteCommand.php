<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Data;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Messages\Models\Message;

/**
 * Command describing a vote cast on a forum post: the post, the voter and the signed
 * value (+1 up, -1 down, 0 clear). The single input shape for CastVoteAction — built
 * by the controller from the resolved message + validated request, never a Request
 * itself.
 *
 * The voter is a Chatable object (not an id) so the Action reads its key directly; the
 * message is the already-resolved Message (the controller resolved + authorized it),
 * so the Action never re-queries it.
 */
final readonly class CastVoteCommand
{
    public function __construct(
        public Message $message,
        public Chatable $voter,
        public int $value,
    ) {}
}
