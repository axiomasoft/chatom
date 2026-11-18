<?php

declare(strict_types=1);

namespace Acme\Threads\Data;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** One node of a reply tree. A tombstone keeps its place and counters and carries no text. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ThreadNode
{
    public function __construct(
        public string $messageId,
        public ?string $parentId,
        public string $rootId,
        public string $path,
        public int $depth,
        public int $replyCount,
        public ?string $lastReplyAt,
        public bool $tombstone,
        public ?string $body,
    ) {}
}
