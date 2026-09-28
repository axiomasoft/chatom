<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Resources;

use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;

/**
 * Preserve source cursor coordinates when its rows become immutable views.
 *
 * @extends CursorPaginator<int, mixed>
 */
final class ProjectedCursorPaginator extends CursorPaginator
{
    private readonly ?Cursor $next;

    private readonly ?Cursor $previous;

    /**
     * @param  CursorPaginator<int, mixed>  $source
     * @param  Collection<int, mixed>  $items
     */
    public function __construct(CursorPaginator $source, Collection $items)
    {
        $this->next = $source->nextCursor();
        $this->previous = $source->previousCursor();
        parent::__construct([], $source->perPage(), $source->cursor(), $source->getOptions());
        $this->hasMore = $source->hasMorePages();
        $this->setCollection($items);
    }

    public function nextCursor(): ?Cursor
    {
        return $this->next;
    }

    public function previousCursor(): ?Cursor
    {
        return $this->previous;
    }
}
