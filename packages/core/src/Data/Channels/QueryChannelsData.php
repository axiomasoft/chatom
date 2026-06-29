<?php

declare(strict_types=1);

namespace Chatom\Data\Channels;

/**
 * Criteria for a cursor-paginated channel listing.
 */
final readonly class QueryChannelsData
{
    public function __construct(
        public ?string $type = null,
        public ?string $panel = null,
        public bool $includeArchived = false,
        public ?string $cursor = null,
        public int $limit = 50,
    ) {}
}
