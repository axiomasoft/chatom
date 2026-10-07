<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Bench\Console\Concerns\ResolvesRun;
use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Direct\Timing;
use Chatom\Bench\Metrics\Collector;
use Chatom\Bench\Metrics\PgSnapshot;
use Chatom\Bench\Results\ResultAssembler;
use Chatom\Bench\Results\ResultBuilder;
use Chatom\Bench\Results\ResultFile;
use Chatom\Bench\Results\Values;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * `bench:summarize {profile}`: turns the repetition chunks of an HTTP profile into one result. Exit code 3 means the p95
 * of the primary operation varied more than 10% with fewer than five repetitions: run more and summarize again.
 */
final class SummarizeCommand extends Command
{
    use ResolvesRun;

    public const int NEEDS_MORE_REPS = 3;

    protected $signature = 'bench:summarize
        {profile : Catalog id, e.g. H-SEND-MANY}
        {--tier=ci}
        {--out=runs : Directory below bench/results for the summary}';

    protected $description = 'Assemble the repetition chunks of an HTTP profile into a result';

    public function handle(): int
    {
        try {
            $tier = $this->tier();
            $entry = ProfileCatalog::load()->entry(Values::string($this->argument('profile')));
            $files = (($matches = glob($this->resultsDir().'/runs/'.$entry['id'].'-'.$tier->name.'-rep*.chunk.json')) !== false ? $matches : []);
            natsort($files);

            if ($files === []) {
                throw new RuntimeException('No repetition chunks: run `make run` first.');
            }

            $chunks = array_map(static fn (string $file): array => Values::record(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)), array_values($files));
            $reps = array_map(static fn (array $chunk): array => ResultBuilder::readRep($chunk['rep']), $chunks);
            $primary = Values::string($entry['primary_op']);
            $locks = [];

            foreach ($chunks as $chunk) {
                $locks = [...$locks, ...array_values(Values::integers($chunk['locks']))];
            }

            [$warmup, $duration] = Timing::for($tier);
            $lock = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/versions.lock.json'), true, 8, JSON_THROW_ON_ERROR);
            $result = ResultAssembler::assemble(
                db: Collector::connection(),
                profile: ['id' => $entry['id'], 'driver' => 'http', 'params' => ['script' => Values::string($entry['script'] ?? throw new RuntimeException('HTTP profile requires a script.')), 'model' => 'k6', 'rate_scale' => (float) (Values::environment('RATE_SCALE', 1))]],
                primaryOp: $primary,
                tier: $tier->name,
                seed: $this->seedOf($tier),
                manifestSha256: $this->manifestSha($tier),
                startedAt: gmdate('Y-m-d\TH:i:s\Z', (int) strtotime(Values::string($chunks[0]['since']).' UTC')),
                workers: 0,
                warmupS: (float) (Values::environment('WARMUP', $warmup)),
                durationS: (float) (Values::environment('DURATION', $duration)),
                reps: $reps,
                deltas: array_map(static fn (array $chunk): array => PgSnapshot::readDelta($chunk['delta']), $chunks),
                lockSamples: $locks,
                rawPath: implode(',', array_map(static fn (array $chunk): string => Values::string(Values::record($chunk['raw'])['path']), $chunks)),
                rawSha256: hash('sha256', implode('', array_map(static fn (array $chunk): string => Values::string(Values::record($chunk['raw'])['sha256']), $chunks))),
                k6: substr(Values::string(strrchr(Values::string(Values::record(Values::record(Values::record($lock)['images'])['k6'])['ref']), ':')), 1),
            );
            $path = ResultFile::write($this->resultsDir().'/'.Values::string($this->option('out')), $entry['id'].'.json', $result);
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['summary'] as $op => $summary) {
            $this->line(sprintf('%-28s p50 %9.3f  p95 %9.3f  p99 %9.3f  cv %.3f  %9.1f/s', $op, $summary['p50'], $summary['p95'], $summary['p99'], $summary['cv_p95'], $summary['throughput_median']));
        }

        $this->components->info($path);

        $unstable = isset($result['summary'][$primary]) && $result['summary'][$primary]['cv_p95'] > ResultBuilder::STABLE_CV;

        return $unstable && count($reps) < 5 ? self::NEEDS_MORE_REPS : self::SUCCESS;
    }
}
