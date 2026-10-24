<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Messages\Models\Message;
use Illuminate\Pagination\CursorPaginator;

/** Source probe: a feature repository hands a core model across its seam. Never executed. */
final class PostsProbe
{
    public function latest(): Message
    {
        return new Message;
    }

    /** @return CursorPaginator<int, Message> */
    public function page(): CursorPaginator
    {
        return new CursorPaginator([], 10);
    }
}
