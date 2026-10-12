<?php

declare(strict_types=1);

use Chatom\Bench\Dataset\Generator;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Direct\ProfileRun;
use Chatom\Bench\Metrics\Collector;
use Chatom\Bench\Results\ResultFile;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Contracts\Encryption\StringEncrypter;

function directRunnerSeed(): mixed
{
    return (new Generator(Tier::mini(), app(SpaceDefinitions::class), app(SpaceTransactions::class), app(StringEncrypter::class)))->run();
}

/** @param  list<string>  $ops */
function directRunnerCheck(object $manifest, string $profile, array $ops): void
{
    $tier = Tier::mini();
    $raw = sys_get_temp_dir().'/bench-raw-'.uniqid();
    $run = new ProfileRun(Collector::connection());

    $result = $run->execute(
        ProfileCatalog::load()->make($profile, $tier, new Layout($tier)),
        $tier,
        $manifest->sha256(),
        $raw,
        Layout::DEFAULT_SEED,
        ['reps' => 1, 'workers' => 2, 'warmup' => 0.0, 'duration' => 2.0],
    );

    expect(ResultFile::violations($result))->toBe([])
        ->and($result['reps'][0]['errors'])->toBe(0)
        ->and($result['reps'][0]['ops'])->toBeGreaterThan(0)
        ->and(array_keys($result['summary']))->toEqualCanonicalizing($ops)
        ->and($result['profile']['driver'])->toBe('direct')
        ->and($result['dataset']['manifest_sha256'])->toBe($manifest->sha256())
        ->and($result['raw']['sha256'])->toHaveLength(64)
        ->and(glob($raw.'/rep1/stage0/w*.ndjson'))->toHaveCount(2);
}
