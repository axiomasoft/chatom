<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Api;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;

#[Api(since: '1.0')]
final readonly class EditMessage
{
    /** @param array<string, mixed>|null $extraData */
    public function __construct(
        public MessageId $message,
        public ActorRef $actor,
        public MessageDocument $content,
        public ?SpaceId $space = null,
        public ?int $expectedRevision = null,
        public ?array $extraData = null,
    ) {
        if ($expectedRevision !== null && $expectedRevision < 1) {
            throw InvalidCommandException::field(self::class, 'expectedRevision', 'must be positive');
        }
    }
}
