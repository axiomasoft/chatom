<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Data;

/**
 * Criteria for a cursor-paginated channel listing.
 */
final readonly class QueryChannelsInput
{
    public function __construct(
        public ?string $type = null,
        public ?string $space = null,
        public bool $includeArchived = false,
        public ?string $cursor = null,
        public int $limit = 50,
    ) {}
}
