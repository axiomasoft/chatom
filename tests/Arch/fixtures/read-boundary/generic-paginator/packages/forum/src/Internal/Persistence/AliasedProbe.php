<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Messages\Models\Message as Post;
use Illuminate\Pagination\LengthAwarePaginator;

/** Source probe: an aliased foreign model in a generic paginator and a class-string path. Never executed. */
final class AliasedProbe
{
    /** @var class-string<Post> */
    public string $postClass = Post::class;

    /** @return LengthAwarePaginator<int, Post> */
    public function pages(): LengthAwarePaginator
    {
        return new LengthAwarePaginator([], 0, 10);
    }
}
