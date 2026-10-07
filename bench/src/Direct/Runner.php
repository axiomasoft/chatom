<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Forks the workers of one stage and keeps the measurement clock. Workers share one start timestamp with the
 * parent, so "warm-up over" and "measurement over" mean the same instant everywhere; the parent uses the window to
 * snapshot PostgreSQL counters and sample locks while the children only record latencies (closed model).
 */
final class Runner
{
    private const int TICK_US = 250_000;

    /** First distinct errors of a stage land in `errors.log` next to the samples (debugging aid, not a metric). */
    private const int ERROR_LOG_LIMIT = 5;

    /**
     * @param  Closure(): void|null  $onMeasureStart  parent, when warm-up ends
     * @param  Closure(): void|null  $onTick  parent, every 250 ms of the measured window
     * @param  Closure(): void|null  $onMeasureEnd  parent, when the measured window ends
     * @return array{samples: list<array{op: string, ms: float, ok: bool}>, window_s: float}
     */
    public function run(Profile $profile, Stage $stage, string $directory, ?Closure $onMeasureStart = null, ?Closure $onTick = null, ?Closure $onMeasureEnd = null): array
    {
        if (! function_exists('pcntl_fork')) {
            throw new RuntimeException('The direct runner needs the pcntl extension.');
        }

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create [{$directory}].");
        }

        $this->disconnectAll();
        $start = hrtime(true);
        $measureStart = $start + (int) ($stage->warmupS * 1e9);
        $end = $stage->durationS === null ? PHP_INT_MAX : $measureStart + (int) ($stage->durationS * 1e9);
        $pids = [];

        for ($worker = 0; $worker < $stage->workers; $worker++) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException('pcntl_fork failed.');
            }

            if ($pid === 0) {
                // No exit(): the child inherits the parent's shutdown handlers (test runner, framework terminate).
                $this->work($profile, $stage, $worker, $directory, $measureStart, $end);
                $this->vanish();
            }

            $pids[$pid] = $worker;
        }

        while (hrtime(true) < $measureStart) {
            Sleep::usleep(10_000);
        }

        if ($onMeasureStart instanceof Closure) {
            $onMeasureStart();
        }

        $windowStart = hrtime(true);
        $crashed = 0;

        while (true) {
            if ($onTick instanceof Closure) {
                $onTick();
            }

            $crashed += $this->reap($pids, $directory);

            if ($pids === [] || ($stage->durationS !== null && hrtime(true) >= $end)) {
                break;
            }

            Sleep::usleep(self::TICK_US);
        }

        $windowEnd = hrtime(true);

        if ($onMeasureEnd instanceof Closure) {
            $onMeasureEnd();
        }

        while ($pids !== []) {
            $crashed += $this->reap($pids, $directory, block: true);
        }

        if ($crashed > 0) {
            throw new RuntimeException("{$crashed} worker(s) of profile [{$profile->id()}] exited abnormally; see {$directory}/errors.log.");
        }

        return ['samples' => SampleReader::readDir($directory), 'window_s' => ($windowEnd - $windowStart) / 1e9];
    }

    /** @param array<int, int> $pids pid => worker */
    private function reap(array &$pids, string $directory, bool $block = false): int
    {
        $crashed = 0;

        foreach ($pids as $pid => $worker) {
            $done = pcntl_waitpid($pid, $status, $block ? 0 : WNOHANG);

            if ($done === 0) {
                continue;
            }

            unset($pids[$pid]);
            // Workers end without exit handlers, so the exit status says nothing; the marker is written after a clean finish.
            $crashed += is_file("{$directory}/w{$worker}.ok") ? 0 : 1;

            if ($block) {
                break;
            }
        }

        return $crashed;
    }

    private function work(Profile $profile, Stage $stage, int $worker, string $directory, int $measureStart, int $end): int
    {
        try {
            mt_srand(20261006 + $worker);
            $profile->boot($worker, $stage);
            $out = fopen("{$directory}/w{$worker}.ndjson", 'wb');

            if ($out === false) {
                return 2;
            }

            $logged = 0;

            while (($t0 = hrtime(true)) < $end) {
                try {
                    $op = $profile->iteration($worker);
                    $ok = true;
                } catch (Throwable $e) {
                    $op = $profile->opName();
                    $ok = false;

                    if ($logged < self::ERROR_LOG_LIMIT) {
                        $logged++;
                        file_put_contents("{$directory}/errors.log", sprintf("w%d %s: %s\n", $worker, $e::class, substr($e->getMessage(), 0, 400)), FILE_APPEND);
                    }
                }

                if ($op === null) {
                    break;
                }

                $ms = (hrtime(true) - $t0) / 1e6;

                if ($t0 >= $measureStart) {
                    fwrite($out, json_encode(['op' => $op, 'ms' => round($ms, 4), 'ok' => $ok], JSON_THROW_ON_ERROR)."\n");
                }

                $pause = $profile->pace($worker, $ms);

                if ($pause > 0) {
                    Sleep::usleep($pause);
                }
            }

            fclose($out);
            touch("{$directory}/w{$worker}.ok");

            return 0;
        } catch (Throwable $e) {
            file_put_contents("{$directory}/errors.log", sprintf("w%d boot %s: %s\n", $worker, $e::class, substr($e->getMessage(), 0, 400)), FILE_APPEND);

            return 1;
        }
    }

    /** Ends a forked child at once, skipping every inherited shutdown handler and destructor. */
    private function vanish(): never
    {
        posix_kill(posix_getpid(), 9);

        exit(1);
    }

    /**
     * Closes every connection of the parent before it forks, so no child inherits a live socket: a child that closed
     * a shared PostgreSQL socket would end the parent's session, while a child that never opened one cannot. Children
     * connect lazily. An in-memory SQLite database is kept: it only exists inside this process (children copy it).
     */
    private function disconnectAll(): void
    {
        foreach (array_keys((array) config('database.connections')) as $name) {
            $config = (array) config("database.connections.{$name}");

            if (($config['driver'] ?? null) === 'sqlite' && ($config['database'] ?? null) === ':memory:') {
                continue;
            }

            DB::disconnect((string) $name);
        }

        if (app()->bound('redis')) {
            resolve('redis')->purge();
        }
    }
}
