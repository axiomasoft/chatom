<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB;

/** Source probe: a shared row lock on a core table. Never executed. */
final class SharedLock
{
    public function lock(): mixed
    {
        return DB::table('chatom_channels')->where('id', 1)->sharedLock()->first();
    }
}
