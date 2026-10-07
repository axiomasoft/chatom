<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Bench\Console\Concerns\ResolvesRun;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Direct\ProfileRun;
use Chatom\Bench\Metrics\Collector;
use Chatom\Bench\Results\ResultFile;
use Chatom\Bench\Results\Values;
use Illuminate\Console\Command;
use Throwable;

/** `bench:direct {profile}`: run one direct profile against the seeded database and write its result. */
final class DirectCommand extends Command
{
    use ResolvesRun;

    protected $signature = 'bench:direct
        {profile : Catalog id, e.g. D-SEND-MANY}
        {--tier=ci : Dataset tier the database was seeded with}
        {--reps=3 : Repetitions (up to 5 when the p95 is not stable)}
        {--out=runs : Directory below bench/results for the summary}
        {--workers= : Override the worker count of every stage}
        {--warmup= : Override the warm-up seconds}
        {--duration= : Override the measured seconds}';

    protected $description = 'Run a direct (in-process) bench profile';

    public function handle(): int
    {
        try {
            $tier = $this->tier();
            $seed = $this->seedOf($tier);
            $profile = ProfileCatalog::load()->make(Values::string($this->argument('profile')), $tier, new Layout($tier, $seed));
            $raw = $this->resultsDir().'/'.Values::string($this->option('out')).'/raw/'.gmdate('Ymd-His').'-'.$profile->id().'-'.$tier->name;
            $run = new ProfileRun(Collector::connection());
            $result = $run->execute($profile, $tier, $this->manifestSha($tier), $raw, $seed, [
                'reps' => (int) $this->option('reps'),
                'workers' => $this->option('workers') === null ? null : (int) $this->option('workers'),
                'warmup' => $this->option('warmup') === null ? null : (float) $this->option('warmup'),
                'duration' => $this->option('duration') === null ? null : (float) $this->option('duration'),
            ]);
            $path = ResultFile::write($this->resultsDir().'/'.Values::string($this->option('out')), $profile->id().'.json', $result);
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['summary'] as $op => $summary) {
            $this->line(sprintf('%-28s p50 %9.3f  p95 %9.3f  p99 %9.3f  cv %.3f  %9.1f/s', $op, $summary['p50'], $summary['p95'], $summary['p99'], $summary['cv_p95'], $summary['throughput_median']));
        }

        $this->components->info(($result['stable'] ?? true ? '' : 'UNSTABLE (cv p95 > 10%) ').$path);

        return (ResultFile::cleanup($result)['cleanup_status'] ?? 'healthy') === 'healthy' ? self::SUCCESS : self::FAILURE;
    }
}
