<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Persistence;

use Illuminate\Support\Facades\DB;

/** Source probe: core writes a feature-owned table. Never executed. */
final class ForeignFeatureInsert
{
    public function run(): void
    {
        DB::table('chatom_forum_topics')->insert(['channel_id' => 1]);
        DB::table('chatom_polls')->where('id', 1)->delete();
    }
}
