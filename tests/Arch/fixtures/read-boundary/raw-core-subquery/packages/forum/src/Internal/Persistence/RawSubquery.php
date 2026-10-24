<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Source probe: a core table read in a sub-select and in raw SQL. Never executed. */
final class RawSubquery
{
    public function viaExists(Builder $outer): Builder
    {
        return $outer->whereExists(static function ($query): void {
            $query->from('chatom_members')->whereColumn('chatom_members.channel_id', 'chatom_forum_topics.channel_id');
        });
    }

    public function viaRaw(): array
    {
        return DB::select('select id from chatom_messages where deleted_at is null');
    }
}
