<?php

declare(strict_types=1);

namespace Chatom\Bench\Metrics;

use Chatom\Bench\Results\Values;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** The collector's own connection: same database as the application, never shared with the load generators. */
final class Collector
{
    public const string NAME = 'bench_collector';

    public static function connection(): Connection
    {
        $default = Values::string(config('database.default'));
        config(['database.connections.'.self::NAME => config("database.connections.{$default}")]);

        return DB::connection(self::NAME);
    }
}
