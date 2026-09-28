<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Spaces\SpaceRegistry;
use Chatom\Spaces\SpaceTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;

/** The single configured connection for all forum-owned sidecar schema. */
final class ForumSchemaConnection
{
    public static function connection(): Connection
    {
        $space = app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));

        return SpaceTransaction::connection($space);
    }

    public static function schema(): Builder
    {
        return self::connection()->getSchemaBuilder();
    }
}
