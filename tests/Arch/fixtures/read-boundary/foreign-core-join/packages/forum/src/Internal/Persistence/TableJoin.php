<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB;

/** Source probe: an own table joined to a core table. Never executed. */
final class TableJoin
{
    public function rows(): array
    {
        return DB::table('chatom_forum_topics as t')
            ->join('chatom_channels as c', 'c.id', '=', 't.channel_id')
            ->get()
            ->all();
    }
}
