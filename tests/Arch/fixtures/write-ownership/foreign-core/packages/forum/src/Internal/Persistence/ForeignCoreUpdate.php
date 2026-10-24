<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB;

/** Source probe: the audited feature to core UPDATE, inside a folder named Persistence. Never executed. */
final class ForeignCoreUpdate
{
    public function run(): void
    {
        DB::table('chatom_messages')->where('id', 1)->update(['body' => 'bypass']);
    }
}
