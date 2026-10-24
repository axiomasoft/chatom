<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB;

/** Source probe: a raw read of a core table with no foreign model in sight. Never executed. */
final class TableSelect
{
    public function ids(): array
    {
        return DB::table('chatom_messages')->where('channel_id', 1)->pluck('id')->all();
    }
}
