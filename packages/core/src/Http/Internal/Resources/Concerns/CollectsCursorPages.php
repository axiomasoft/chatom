<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Resources\Concerns;

use Chatom\Http\Resources\CursorResourceCollection;
use Illuminate\Pagination\CursorPaginator;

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
        return new CursorResourceCollection($resource, static::class);
    }

    /**
     * @param  CursorPaginator<int, mixed>  $source
     * @param  list<object>  $views
     */
    public static function collectionFromPage(CursorPaginator $source, array $views): CursorResourceCollection
    {
        return CursorResourceCollection::project($source, static::class, $views);
    }
}
