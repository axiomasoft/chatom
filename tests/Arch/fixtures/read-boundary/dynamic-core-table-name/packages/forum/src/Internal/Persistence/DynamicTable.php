<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB;

/** Source probe: a table name no static rule resolves must fail, not pass silently. Never executed. */
final class DynamicTable
{
    public function read(string $table): array
    {
        return DB::table($table)->get()->all();
    }
}
