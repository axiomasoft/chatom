<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Drivers;

use Chatom\Messages\Contracts\SearchDriver;
use Illuminate\Support\Collection;

/**
 * No-op search backend. Indexing is dropped and every query returns an empty
 * result set. Unlike storage, search degrades gracefully — a missing index just
 * means "no hits", never a data-integrity lie — so silence is acceptable here.
 */
final class NullSearchDriver implements SearchDriver
{
    public function indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void
    {
        // Intentionally no-op: no search backend configured.
    }

    public function deleteMessage(string $messageId): void
    {
        // Intentionally no-op: no search backend configured.
    }

    public function search(string $channelId, string $query, int $limit = 20): Collection
    {
        return new Collection;
    }
}
