<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;

/** The single configured connection for all forum-owned sidecar schema. */
final class ForumSchemaConnection
{
    public static function connection(): Connection
    {
        $space = app(SpaceDefinitions::class)->get(SpaceId::from(app(ForumSettings::class)->space));

        return app(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));
    }

    public static function schema(): Builder
    {
        return self::connection()->getSchemaBuilder();
    }
}
