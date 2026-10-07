<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use ArrayObject;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Metrics\LockSampler;
use Chatom\Bench\Metrics\PgSnapshot;
use Chatom\Bench\Results\ResultAssembler;
use Chatom\Bench\Results\ResultBuilder;
use Illuminate\Database\Connection;

/**
 * @phpstan-import-type Rep from \Chatom\Bench\Results\ResultFile
 * @phpstan-import-type Result from \Chatom\Bench\Results\ResultFile
 * @phpstan-import-type Snapshot from PgSnapshot
 * @phpstan-import-type Delta from PgSnapshot
 *
 * Runs one direct profile: the repetitions, the PostgreSQL snapshots around every measured window, the lock sampler,
 * and the assembly of a result in format v1. A profile whose p95 is not stable after the usual three repetitions gets
 * up to two more; if it still varies more than 10% the result says `"stable": false` and is never published as a number.
 */
final readonly class ProfileRun
{
    public const int MAX_REPS = 5;

    public function __construct(private Connection $collector, private Runner $runner = new Runner) {}

    /**
     * @param  array{reps?: int, warmup?: float|null, duration?: float|null, workers?: int|null}  $options
     * @return Result a result that validates against `bench/schema/result.v1.json`
     */
    public function execute(Profile $profile, Tier $tier, string $manifestSha256, string $rawRoot, int $seed, array $options = []): array
    {
        $reps = max(1, $options['reps'] ?? 3);
        $stages = array_map(
            static fn (Stage $stage): Stage => ($options['workers'] ?? null) !== null ? $stage->withWorkers($options['workers']) : $stage,
            $profile->stages(),
        );
        $stages = array_map(static fn (Stage $stage): Stage => $stage->withTiming($options['warmup'] ?? null, $options['duration'] ?? null), $stages);

        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        $primary = $profile->primaryOp();
        $results = [];
        $deltas = [];
        $lockSamples = [];
        $since = gmdate('Y-m-d H:i:s');

        for ($rep = 1; $rep <= self::MAX_REPS; $rep++) {
            if ($rep > $reps && ! $this->unstable($results, $primary)) {
                break;
            }

            [$result, $repDeltas, $repLocks] = $this->repetition($profile, $stages, $rawRoot."/rep{$rep}");
            $results[] = $result;
            $deltas = [...$deltas, ...$repDeltas];
            $lockSamples = [...$lockSamples, ...$repLocks];
        }

        $first = $stages[0];

        return ResultAssembler::assemble(
            db: $this->collector,
            profile: [
                'id' => $profile->id(),
                'driver' => 'direct',
                'params' => [...$profile->params(), 'stages' => array_map(
                    static fn (Stage $stage): array => ['suffix' => $stage->suffix, 'workers' => $stage->workers, 'warmup_s' => $stage->warmupS, 'duration_s' => $stage->durationS],
                    $stages,
                )],
            ],
            primaryOp: $primary,
            tier: $tier->name,
            seed: $seed,
            manifestSha256: $manifestSha256,
            startedAt: $startedAt,
            workers: max([0, ...array_map(static fn (Stage $stage): int => $stage->workers, $stages)]),
            warmupS: $first->warmupS,
            durationS: $first->durationS ?? 1.0,
            reps: $results,
            deltas: $deltas,
            lockSamples: $lockSamples,
            rawPath: $rawRoot.'/',
            rawSha256: SampleReader::digest($rawRoot),
            queue: $profile->queue($since),
        );
    }

    /**
     * @param  list<Stage>  $stages
     * @return array{0: Rep, 1: list<Delta>, 2: list<int>}
     */
    private function repetition(Profile $profile, array $stages, string $directory): array
    {
        $latencies = [];
        $windows = [];
        $errors = 0;
        $seconds = 0.0;
        $deltas = [];
        $locks = [];
        $retries = 0;

        foreach ($stages as $index => $stage) {
            $profile->prepare($stage);
            $sampler = new LockSampler($this->collector);
            $this->collector->disconnect();
            $window = $this->collector;
            /** @var ArrayObject<string, Snapshot|Delta> $marks */
            $marks = new ArrayObject;
            $run = $this->runner->run(
                $profile,
                $stage,
                $directory.'/stage'.$index,
                onMeasureStart: function () use ($marks, $window): void {
                    $marks['begin'] = PgSnapshot::capture($window);
                },
                onTick: $sampler->sample(...),
                onMeasureEnd: function () use ($marks, $window): void {
                    $marks['delta'] = PgSnapshot::delta(PgSnapshot::readSnapshot($marks['begin'] ?? PgSnapshot::capture($window)), PgSnapshot::capture($window));
                },
            );
            $profile->finish($stage);

            foreach ($run['samples'] as $sample) {
                $op = $stage->qualify($sample['op']);

                if ($sample['ok']) {
                    $latencies[$op][] = $sample['ms'];
                    $windows[$op] = $run['window_s'];
                } else {
                    $errors++;
                }
            }

            $seconds += $run['window_s'];
            $deltas[] = isset($marks['delta']) ? PgSnapshot::readDelta($marks['delta']) : null;
            $locks = [...$locks, ...$sampler->samples()];
        }

        $result = ResultBuilder::rep($latencies, $errors, $windows, $seconds, $retries);

        if ($profile->outcome() !== null) {
            $result['outcome'] = $profile->outcome();
        }

        return [$result, array_values(array_filter($deltas, static fn (?array $delta): bool => $delta !== null)), $locks];
    }

    /**
     * @param  list<Rep>  $results
     */
    private function unstable(array $results, string $primary): bool
    {
        $p95 = [];

        foreach ($results as $result) {
            if (isset($result['latency_ms'][$primary])) {
                $p95[] = $result['latency_ms'][$primary]['p95'];
            }
        }

        return ResultBuilder::cv($p95) > ResultBuilder::STABLE_CV;
    }
}
