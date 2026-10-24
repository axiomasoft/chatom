<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Persistence;

use Illuminate\Support\Facades\DB;

/** Source probe: a feature writes a sibling feature's table. Never executed. */
final class ForeignSiblingWrite
{
    public function run(): void
    {
        DB::table('chatom_forum_votes_probe')->where('id', 1)->update(['x' => 1]);
        DB::table('chatom_forum_topics')->where('channel_id', 1)->increment('view_count');
    }
}
