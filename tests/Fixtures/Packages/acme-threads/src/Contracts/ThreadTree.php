<?php

declare(strict_types=1);

namespace Acme\Threads\Contracts;

use Acme\Threads\Data\ThreadNode;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Reads the reply tree of a space. Both listings are keyset pages on the node path: a page is `WHERE path > ? ORDER BY
 * path LIMIT ?`, the same on every engine, with no recursive query. A node of a message the stream does not show comes
 * back as a tombstone (no text), so the tree stays whole.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ThreadTree
{
    /**
     * The top-level nodes of a channel in creation order.
     *
     * @return list<ThreadNode>
     */
    public function roots(SpaceId $space, string $channelId, ?string $afterPath, int $limit): array;

    /**
     * The nodes under a root, the root first, in tree order.
     *
     * @return list<ThreadNode>
     */
    public function subtree(SpaceId $space, string $rootId, ?string $afterPath, int $limit): array;

    /** Depth of the message in its tree (0 for a top-level message), or null when the message does not exist. */
    public function depthOf(SpaceId $space, string $messageId): ?int;
}
