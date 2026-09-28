<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Services;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Configuration\Config;
use Chatom\Mentions\Contracts\MentionRepository;
use Chatom\Mentions\Models\Mention;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * The mentions-inbox read (F2): an actor's own mentions, newest first. A thin
 * read-only delegator over the MentionRepository — no persistence, no Request.
 * Scoping to the actor (user_id = the actor's chatom id) is the authorization:
 * the inbox is the actor's own data, so there is no separate grant to check
 * beyond the caller having resolved the actor at all.
 */
final readonly class MentionService
{
    public function __construct(
        private MentionRepository $mentions,
    ) {}

    /**
     * Cursor-paginated mentions of the acting Chatable, newest first, each with
     * its message eager-loaded. The limit is clamped to the configured maximum by
     * the repository.
     *
     * @return CursorPaginator<int, Mention>
     */
    public function forActor(
        Chatable $actor,
        ?string $cursor = null,
        ?int $limit = null,
        ?string $space = null,
    ): CursorPaginator {
        return $this->mentions->forUser(
            userId: $actor->getChatomId(),
            cursor: $cursor,
            limit: $limit ?? Config::paginationDefault(),
            space: $space,
        );
    }
}
