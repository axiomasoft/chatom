<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Bench\Console\Concerns\ResolvesRun;
use Chatom\Bench\Metrics\Collector;
use Chatom\Bench\Metrics\LockSampler;
use Chatom\Bench\Metrics\PgSnapshot;
use Chatom\Bench\Results\K6PointReader;
use Chatom\Bench\Results\ResultBuilder;
use Chatom\Bench\Results\Values;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * `bench:snapshot begin|end {profile}`: brackets one k6 repetition. `begin` stores the PostgreSQL counters and starts a
 * detached lock sampler; `end` stops it, reads the k6 point file and stores one repetition chunk for `bench:summarize`.
 * The bracket spans the whole k6 run, so the database deltas include its warm-up.
 */
final class SnapshotCommand extends Command
{
    use ResolvesRun;

    protected $signature = 'bench:snapshot
        {action : begin or end}
        {profile : Catalog id, e.g. H-SEND-MANY}
        {--tier=ci}
        {--rep=1}
        {--k6= : end: path of the k6 --out json file (.gz allowed)}';

    protected $description = 'Bracket a k6 repetition with PostgreSQL counters and a lock sampler';

    public function handle(): int
    {
        try {
            return match (Values::string($this->argument('action'))) {
                'begin' => $this->begin(),
                'end' => $this->end(),
                default => throw new RuntimeException('Action must be begin or end.'),
            };
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function prefix(): string
    {
        $directory = $this->resultsDir().'/runs';

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return $directory.'/'.Values::string($this->argument('profile')).'-'.Values::string($this->option('tier')).'-rep'.(int) $this->option('rep');
    }

    private function begin(): int
    {
        $prefix = $this->prefix();

        if ((int) $this->option('rep') === 1) {
            // A new run of this profile starts: forget the chunks of the previous one.
            $staleFiles = glob(dirname($prefix).'/'.Values::string($this->argument('profile')).'-'.Values::string($this->option('tier')).'-rep*');
            foreach ($staleFiles === false ? [] : $staleFiles as $stale) {
                unlink($stale);
            }
        }

        foreach (['.stop', '.locks.json', '.chunk.json'] as $suffix) {
            if (is_file($prefix.$suffix)) {
                unlink($prefix.$suffix);
            }
        }

        file_put_contents($prefix.'.begin.json', json_encode(['snapshot' => PgSnapshot::capture(Collector::connection()), 'since' => gmdate('Y-m-d H:i:s')], JSON_THROW_ON_ERROR));
        DB::disconnect(Collector::NAME);

        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('Cannot fork the lock sampler.');
        }

        if ($pid === 0) {
            posix_setsid();
            // Detach from the exec session, or `docker compose exec` would wait for this sampler to finish.
            fclose(STDIN);
            fclose(STDOUT);
            fclose(STDERR);
            $sampler = new LockSampler(Collector::connection());

            while (! is_file($prefix.'.stop')) {
                $sampler->sample();
                Sleep::usleep(LockSampler::INTERVAL_MS * 1000);
            }

            file_put_contents($prefix.'.locks.json', json_encode($sampler->samples(), JSON_THROW_ON_ERROR));
            posix_kill(posix_getpid(), 9);
        }

        $this->line('snapshot begun, lock sampler '.$pid);

        return self::SUCCESS;
    }

    private function end(): int
    {
        $prefix = $this->prefix();
        $k6 = Values::string($this->option('k6'));

        if (! is_file($prefix.'.begin.json')) {
            throw new RuntimeException('No begin snapshot for this repetition.');
        }

        touch($prefix.'.stop');

        for ($i = 0; $i < 100 && ! is_file($prefix.'.locks.json'); $i++) {
            Sleep::usleep(100_000);
        }

        /** @var array{snapshot: array<string, mixed>, since: string} $begin */
        $begin = json_decode((string) file_get_contents($prefix.'.begin.json'), true, 512, JSON_THROW_ON_ERROR);
        $delta = PgSnapshot::delta(PgSnapshot::readSnapshot($begin['snapshot']), PgSnapshot::capture(Collector::connection()));
        $points = K6PointReader::read($k6);
        $rep = ResultBuilder::rep($points['latencies'], $points['errors'], $points['windows'], $points['window_s']);
        $rep['dropped'] = $points['dropped'];
        $locks = is_file($prefix.'.locks.json') ? json_decode((string) file_get_contents($prefix.'.locks.json'), true, 512, JSON_THROW_ON_ERROR) : [];

        file_put_contents($prefix.'.chunk.json', json_encode([
            'rep' => $rep,
            'delta' => $delta,
            'locks' => $locks,
            'since' => $begin['since'],
            'raw' => ['path' => $k6, 'sha256' => hash_file('sha256', $k6)],
        ], JSON_THROW_ON_ERROR));
        $this->line(sprintf('rep %d: %d ops, %d errors, %d dropped', (int) $this->option('rep'), $rep['ops'], $rep['errors'], $rep['dropped']));

        return self::SUCCESS;
    }
}
