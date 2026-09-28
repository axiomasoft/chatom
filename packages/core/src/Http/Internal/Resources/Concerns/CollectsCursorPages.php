<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Resources\Concerns;

use Chatom\Http\Resources\CursorResourceCollection;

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
}
