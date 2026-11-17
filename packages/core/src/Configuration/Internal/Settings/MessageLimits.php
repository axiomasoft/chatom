<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Packman\Attributes\Internal;

/**
 * Message document bounds. A bound is never 0-means-off: `unbounded` (unsafe, explicit) is the only way
 * to lift them, and the accessors below are the only place that interprets it.
 */
#[Internal]
final readonly class MessageLimits
{
    public function __construct(
        public int $maxLength,
        public int $maxNodes,
        public int $maxContentBytes,
        public int $maxDepth,
        public bool $unbounded = false,
    ) {}

    public function exceedsLength(int $length): bool
    {
        return ! $this->unbounded && $length > $this->maxLength;
    }

    public function exceedsNodes(int $nodes): bool
    {
        return ! $this->unbounded && $nodes > $this->maxNodes;
    }

    public function exceedsBytes(int $bytes): bool
    {
        return ! $this->unbounded && $bytes > $this->maxContentBytes;
    }

    public function exceedsDepth(int $depth): bool
    {
        return ! $this->unbounded && $depth > $this->maxDepth;
    }
}
