<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Api;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;

#[Api(since: '1.0')]
final readonly class UpdateChannel
{
    /**
     * @param  array<string, mixed>|null  $settings
     * @param  array<string, mixed>|null  $extraData
     */
    public function __construct(
        public ChannelId $channel,
        public ActorRef $actor,
        public int $expectedRevision,
        public ?SpaceId $space = null,
        public ?string $name = null,
        public ?string $title = null,
        public ?array $settings = null,
        public ?array $extraData = null,
    ) {
        if ($expectedRevision < 1) {
            throw InvalidCommandException::field(self::class, 'expectedRevision', 'must be positive');
        }
    }
}
