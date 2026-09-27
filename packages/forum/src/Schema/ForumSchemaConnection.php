<?php

declare(strict_types=1);

namespace Chatom\Forum\Schema;

use Chatom\Panels\PanelRegistry;
use Chatom\Support\PanelTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;

/** The single configured connection for all forum-owned sidecar schema. */
final class ForumSchemaConnection
{
    public static function connection(): Connection
    {
        $panel = app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum'));

        return PanelTransaction::connection($panel);
    }

    public static function schema(): Builder
    {
        return self::connection()->getSchemaBuilder();
    }
}
