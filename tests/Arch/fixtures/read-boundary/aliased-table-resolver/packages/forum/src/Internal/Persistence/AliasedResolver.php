<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Schema\Data\SchemaSpace;
use Illuminate\Support\Facades\DB as Database;

/** Source probe: an aliased facade and a space-resolved name reach a core table. Never executed. */
final class AliasedResolver
{
    public function read(SchemaSpace $space): array
    {
        $table = $space->table('messages');

        return Database::table($table)->get()->all();
    }
}
