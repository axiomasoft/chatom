<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Illuminate\Pagination\CursorPaginator;

/** Source probe: an own repository returns its own internal model, paginated. Never executed. */
final class OwnProbe
{
    /** @return CursorPaginator<int, ForumTopic> */
    public function topics(): CursorPaginator
    {
        ForumTopic::query()->where('slug', 'a')->get();

        return new CursorPaginator([], 10);
    }
}
