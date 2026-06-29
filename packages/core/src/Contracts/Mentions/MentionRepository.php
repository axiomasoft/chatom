<?php

declare(strict_types=1);

namespace Chatom\Contracts\Mentions;

use Chatom\Models\Mentions\Mention;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Read access to an actor's mentions (F2 mentions-inbox), resolved panel-aware
 * (D3/D13): the concrete model and physical table come from the panel's
 * model/table map. Read-only — it opens no transactions and dispatches no events;
 * mention rows are written by the send pipeline's ParseMentions pipe.
 */
interface MentionRepository
{
    /**
     * Cursor-paginated mentions of an actor, newest first, each with its message
     * eager-loaded (no N+1). Scoped to user_id = the actor, so a reader only ever
     * sees their own inbox.
     *
     * @return CursorPaginator<int, Mention>
     */
    public function forUser(
        string|int $userId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $panel = null,
    ): CursorPaginator;
}
