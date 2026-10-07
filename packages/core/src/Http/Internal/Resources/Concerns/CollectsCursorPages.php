<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Resources\Concerns;

use Chatom\Http\Resources\CursorResourceCollection;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use UnexpectedValueException;

/**
 * Use the cursor page collection so list endpoints emit `meta.cursor`.
 */
trait CollectsCursorPages
{
    /**
     * @param  mixed  $resource
     */
    public static function collection($resource): CursorResourceCollection
    {
        if (! $resource instanceof CursorPaginator && ! $resource instanceof Collection && ! is_array($resource) && $resource !== null) {
            throw new UnexpectedValueException('Expected a collection or cursor page.');
        }

        return new CursorResourceCollection($resource, static::class);
    }

    /**
     * @param  CursorPaginator<int, *>  $source
     * @param  list<object>  $views
     */
    public static function collectionFromPage(CursorPaginator $source, array $views): CursorResourceCollection
    {
        return CursorResourceCollection::project($source, static::class, $views);
    }
}
