<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Attributes\Api;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Messages\Data\MessageReadLockScope;
use InvalidArgumentException;

#[Api(since: '1.0')]
final readonly class NodeStateWrite
{
    /** @var array<string, mixed> */
    public array $data;

    /** @param array<string, mixed> $data */
    public function __construct(
        public NodeStateKey $key, public ChannelId $channel, public int $version, array $data,
        public ReferencePolicy $reference, public ?string $sourceType, public ?string $sourceId,
        public MessageReadLockScope $locks,
    ) {
        if ($version < 1) {
            throw new InvalidArgumentException('Node version must be positive.');
        }
        $this->data = ImmutableJson::object($data);
    }
}
