<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Views;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageId;
use Chatom\Reactions\Data\ReactionEntryView;
use Chatom\Reactions\Models\Reaction;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class ReactionEntryViewMapper
{
    public function __construct() {}

    public function map(Reaction $reaction): ReactionEntryView
    {
        $createdAt = $reaction->getAttribute('created_at');

        return new ReactionEntryView(
            id: (string) $reaction->getKey(),
            message: MessageId::from($reaction->getAttribute('message_id')),
            actor: ActorRef::of($reaction->getAttribute('user_type'), $reaction->getAttribute('user_id')),
            emoji: (string) $reaction->getAttribute('emoji'),
            createdAt: $createdAt instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($createdAt) : null,
        );
    }
}
