<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB;

/** Source probe: an aggregate over an own table is no crossing. Never executed. */
final class OwnAggregate
{
    public function views(): int
    {
        return (int) DB::table('chatom_forum_topics')->sum('view_count');
    }
}
