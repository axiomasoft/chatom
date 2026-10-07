<?php

declare(strict_types=1);

namespace Chatom\Bench\Metrics;

use Chatom\Bench\Results\Percentiles;
use Chatom\Bench\Results\Values;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;

/**
 * Lag of the asynchronous paths. The outbox is measured from `available_at` to `dispatched_at`; webhook deliveries
 * from creation to the last state change. Percentiles are computed here (nearest-rank) so every driver and database
 * answers the same way.
 */
final class QueueLag
{
    /** @return array{lag_p95_ms: float, retries: int, dlq: int} */
    public static function outbox(Connection $db, string $table, string $since): array
    {
        $rows = $db->table($table)->whereNotNull('dispatched_at')->where('dispatched_at', '>=', $since)->get(['available_at', 'dispatched_at']);
        $lags = [];

        foreach ($rows as $row) {
            $lags[] = max(0.0, (Carbon::parse(Values::string($row->dispatched_at))->getPreciseTimestamp(3) - Carbon::parse(Values::string($row->available_at))->getPreciseTimestamp(3)));
        }

        return ['lag_p95_ms' => $lags === [] ? 0.0 : Percentiles::of($lags, 95), 'retries' => 0, 'dlq' => 0];
    }

    /** @return array{lag_p95_ms: float, retries: int, dlq: int} */
    public static function deliveries(Connection $db, string $table, string $since): array
    {
        $rows = $db->table($table)->where('created_at', '>=', $since)->get(['created_at', 'updated_at', 'status', 'attempts']);
        $lags = [];
        $retries = 0;
        $dead = 0;

        foreach ($rows as $row) {
            $lags[] = max(0.0, Carbon::parse(Values::string($row->updated_at))->getPreciseTimestamp(3) - Carbon::parse(Values::string($row->created_at))->getPreciseTimestamp(3));
            $retries += max(0, Values::integer($row->attempts) - 1);
            $dead += $row->status === 'dead' ? 1 : 0;
        }

        return ['lag_p95_ms' => $lags === [] ? 0.0 : Percentiles::of($lags, 95), 'retries' => $retries, 'dlq' => $dead];
    }
}
