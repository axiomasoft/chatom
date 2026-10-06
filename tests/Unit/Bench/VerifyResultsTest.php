<?php

declare(strict_types=1);

use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Results\HostProfile;
use Chatom\Tests\Support\Bench\ResultFixture;

function verifyDir(array $mutate = [], bool $manifest = true, ?string $hostProfile = null): string
{
    $directory = sys_get_temp_dir().'/bench-verify-'.uniqid();
    mkdir($directory, 0777, true);

    foreach (ProfileCatalog::load()->all() as $entry) {
        $result = ResultFixture::make($entry['id'], $entry['driver'], 3);
        $result['profile']['params']['primary_op'] = 'send';

        if (isset($mutate[$entry['id']])) {
            $result = $mutate[$entry['id']]($result);
        }

        file_put_contents("{$directory}/{$entry['id']}.json", json_encode($result));
    }

    if ($manifest) {
        $manifestData = ['commit' => ResultFixture::make()['commit'], 'tier' => 'ci'];

        if ($hostProfile !== null) {
            $manifestData['host_profile'] = $hostProfile;
            $manifestData['profiles'] = array_fill_keys(
                array_column(ProfileCatalog::load()->all(), 'id'),
                ['mode' => 'gate'],
            );
        }

        file_put_contents("{$directory}/manifest.json", json_encode($manifestData));
    }

    return $directory;
}

/** @return array{0: int, 1: string} */
function runVerify(string $directory, ?string $hostConfig = null): array
{
    $output = [];
    $environment = $hostConfig === null ? '' : 'BENCH_HOST_CONFIG='.escapeshellarg($hostConfig).' ';
    exec($environment.escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 3).'/bench/bin/verify-results.php').' '.escapeshellarg($directory).' 2>&1', $output, $exit);

    return [$exit, implode("\n", $output)];
}

it('accepts a complete directory of valid results', function (): void {
    [$exit, $output] = runVerify(verifyDir());

    expect($exit)->toBe(0, $output);
});

it('rejects a missing profile', function (): void {
    $directory = verifyDir();
    file_put_contents("{$directory}/D-BOOT.json", '{}');
    rename("{$directory}/H-MIXED.json", "{$directory}/misplaced.json");

    [$exit, $output] = runVerify($directory);

    expect($exit)->toBe(1)->and($output)->toContain('H-MIXED: no result')->and($output)->toContain('D-BOOT: schema');
});

it('rejects the violations the baseline must never carry', function (string $profile, Closure $mutate, string $expected): void {
    [$exit, $output] = runVerify(verifyDir([$profile => $mutate]));

    expect($exit)->toBe(1)->and($output)->toContain($expected);
})->with([
    'two repetitions' => ['D-HISTORY', function (array $r): array {
        $r['reps'] = array_slice($r['reps'], 0, 2);
        $r['timing']['reps'] = 2;

        return $r;
    }, 'D-HISTORY: fewer than 3 repetitions'],
    'profiler attached' => ['D-UNREAD', function (array $r): array {
        $r['environment']['profiler'] = 'excimer';

        return $r;
    }, 'D-UNREAD: a profiler was attached'],
    'error rate above 1%' => ['D-JOIN-STORM', function (array $r): array {
        $r['reps'][1]['errors'] = 5000;

        return $r;
    }, 'D-JOIN-STORM: repetition 2 has more than 1% errors'],
    'foreign commit' => ['D-SWEEP', function (array $r): array {
        $r['commit'] = str_repeat('a', 40);

        return $r;
    }, 'D-SWEEP: commit differs from manifest.json'],
    'summary without cv' => ['H-LARGE-DOC', function (array $r): array {
        unset($r['summary']['send']['cv_p95']);

        return $r;
    }, 'H-LARGE-DOC: schema'],
]);

it('requires the manifest', function (): void {
    [$exit, $output] = runVerify(verifyDir(manifest: false));

    expect($exit)->toBe(1)->and($output)->toContain('manifest.json is missing');
});

it('accepts an error-heavy profile only when this host classifies it as a ceiling', function (): void {
    $directory = verifyDir([
        'H-HISTORY' => function (array $result): array {
            $result['reps'][0]['errors'] = 5000;

            return $result;
        },
    ], hostProfile: 'test-xeon');
    $manifest = json_decode((string) file_get_contents("{$directory}/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    $manifest['profiles']['H-HISTORY'] = ['mode' => 'ceiling'];
    file_put_contents("{$directory}/manifest.json", json_encode($manifest));

    $config = $directory.'/host.local.json';
    file_put_contents($config, json_encode([
        'schema' => HostProfile::SCHEMA,
        'id' => 'test-xeon',
        'label' => 'Test Xeon',
        'host' => ResultFixture::make()['environment']['host'],
        'profiles' => [
            'H-HISTORY' => ['mode' => 'ceiling', 'reason' => 'Local saturation ceiling.'],
        ],
    ]));

    [$exit, $output] = runVerify($directory, $config);

    expect($exit)->toBe(0, $output)->and($output)->toContain('OK:');
});
