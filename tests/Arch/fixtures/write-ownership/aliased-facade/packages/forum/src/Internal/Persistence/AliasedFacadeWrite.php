<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB as Database;
use Illuminate\Database\Connection as Link;

/** Source probe: an aliased facade and a typed connection reach a core table. Never executed. */
final class AliasedFacadeWrite
{
    public function __construct(private readonly Link $link) {}

    public function viaAlias(): void
    {
        Database::table('chatom_channels')->where('id', 1)->delete();
    }

    public function viaConnection(): void
    {
        $this->link->table('chatom_members')->upsert([['id' => 1]], ['id']);
    }

    public function viaLocal(): void
    {
        $query = Database::connection()->table('chatom_pins');
        $query->insertGetId(['id' => 1]);
    }
}
