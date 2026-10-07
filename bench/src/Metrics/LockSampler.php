<?php

declare(strict_types=1);

namespace Chatom\Bench\Metrics;

use Chatom\Bench\Results\Percentiles;
use Chatom\Bench\Results\Values;
use Illuminate\Database\Connection;

/** Counts sessions waiting for a lock; sampled by the parent every 250 ms on its own connection. */
final class LockSampler
{
    public const int INTERVAL_MS = 250;

    /** @var list<int> */
    private array $samples = [];

    public function __construct(private readonly Connection $db) {}

    public function sample(): void
    {
        $this->samples[] = $this->db->getDriverName() === 'pgsql'
            ? Values::integer($this->db->scalar('SELECT count(*) FILTER (WHERE NOT granted) FROM pg_locks WHERE database = (SELECT oid FROM pg_database WHERE datname = current_database())'))
            : 0;
    }

    /** @return array{samples: int, max_waiting: int, p95_waiting: int} */
    public function stats(): array
    {
        return self::summarize($this->samples);
    }

    /** @return list<int> */
    public function samples(): array
    {
        return $this->samples;
    }

    /**
     * @param  list<int>  $samples
     * @return array{samples: int, max_waiting: int, p95_waiting: int}
     */
    public static function summarize(array $samples): array
    {
        if ($samples === []) {
            return ['samples' => 0, 'max_waiting' => 0, 'p95_waiting' => 0];
        }

        return [
            'samples' => count($samples),
            'max_waiting' => max($samples),
            'p95_waiting' => (int) Percentiles::of($samples, 95),
        ];
    }
}
