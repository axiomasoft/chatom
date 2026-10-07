<?php

declare(strict_types=1);

use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Results\Comparison;
use Chatom\Bench\Results\HostProfile;
use Chatom\Bench\Results\ResultFile;
use Chatom\Tests\Support\Bench\ResultFixture;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir().'/chatom-compare-'.bin2hex(random_bytes(6));
    mkdir($this->directory);
});
afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->directory);
});

function comparisonCli(array $arguments): Process
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bench/bin/compare.php', ...$arguments], env: ['BENCH_HOST_CONFIG' => false]);
    $process->run();

    return $process;
}

function pairedFixtures(string $directory, array $base, array $head): void
{
    foreach (Comparison::SMOKE_PROFILES as $id) {
        for ($pair = 1; $pair <= 7; $pair++) {
            foreach (['base' => $base[$pair - 1], 'head' => $head[$pair - 1]] as $side => $value) {
                $result = ResultFixture::make($id);
                $result['reps'][0]['latency_ms']['send']['p95'] = $value;
                ResultFile::write("{$directory}/{$id}/{$pair}", $side.'.json', $result);
            }
        }
    }
}

it('implements the three PR worked examples including CLI exit codes', function (array $base, array $head, int $code, string $status): void {
    pairedFixtures($this->directory, $base, $head);
    $process = comparisonCli(['--gate=pr', '--pairs='.$this->directory]);

    expect($process->getExitCode())->toBe($code, $process->getErrorOutput())
        ->and(json_decode($process->getOutput(), true)['profiles']['D-HISTORY']['status'])->toBe($status);
})->with([
    'absolute floor' => [array_fill(0, 7, 10.0), [13.0, 12.5, 13.0, 12.0, 13.0, 12.4, 13.0], 0, 'PASS'],
    'regression' => [array_fill(0, 7, 40.0), array_fill(0, 7, 50.0), 1, 'FAIL'],
    'noisy series' => [array_fill(0, 7, 10.0), [8.0, 14.0, 9.0, 15.0, 10.0, 16.0, 11.0], 78, 'INCONCLUSIVE'],
]);

it('fails a demonstrable regression even when its ratios are noisy', function (): void {
    expect(Comparison::paired(array_fill(0, 7, 40.0), [60.0, 80.0, 100.0, 120.0, 140.0, 160.0, 180.0])['exit'])->toBe(1);
});

it('rejects incomplete and mismatched paired evidence instead of going green', function (string $mutation, string $needle): void {
    pairedFixtures($this->directory, array_fill(0, 7, 40.0), array_fill(0, 7, 40.0));
    $path = $this->directory.'/D-HISTORY/1/head.json';
    $result = ResultFile::read($path);
    match ($mutation) {
        'host' => $result['environment']['host']['cpus'] = 28,
        'timing' => $result['timing']['duration_s'] = 15,
        'dataset' => $result['dataset']['seed'] = 42,
        'errors' => $result['reps'][0]['errors'] = 58000,
        'profiler' => $result['environment']['profiler'] = 'excimer',
        'samples' => $result['reps'][0]['latency_ms'] = ['other' => $result['reps'][0]['latency_ms']['send']],
        default => null,
    };
    file_put_contents($path, json_encode($result));

    if ($mutation === 'missing') {
        unlink($path);
    }
    $process = comparisonCli(['--gate=pr', '--pairs='.$this->directory]);
    expect($process->getExitCode())->toBe(2)->and($process->getErrorOutput())->toContain($needle);
})->with([
    ['host', 'environment.host'], ['timing', 'timing.duration_s'], ['dataset', 'dataset'],
    ['errors', 'Errors'], ['profiler', 'unprofiled'], ['samples', 'samples'], ['missing', 'head.json'],
]);

it('uses the calibrated threshold without weakening the absolute floor', function (): void {
    expect(Comparison::paired(array_fill(0, 7, 40.0), array_fill(0, 7, 50.0), 0.30)['exit'])->toBe(0);
});

it('fails nightly on a regressed catalog profile and rejects a missing one', function (): void {
    $host = HostProfile::fromArray(['schema' => HostProfile::SCHEMA, 'id' => 'test-host', 'label' => 'Test host', 'host' => ResultFixture::make()['environment']['host'], 'profiles' => []]);
    $host->write($this->directory.'/host.local.json');
    foreach (['base', 'head'] as $side) {
        foreach (ProfileCatalog::load()->all() as $entry) {
            $result = ResultFixture::make($entry['id'], $entry['driver'], 3);
            foreach ($result['reps'] as &$rep) {
                $rep['latency_ms']['send']['p95'] = $side === 'head' && $entry['id'] === 'D-HISTORY' ? 51.0 : 40.0;
            }
            unset($rep);
            ResultFile::write($this->directory.'/'.$side, $entry['id'].'.json', $result);
        }
        file_put_contents($this->directory.'/'.$side.'/manifest.json', json_encode(['host_profile' => $host->id(), 'host' => $host->host()]));
    }
    $arguments = ['--gate=nightly', '--base='.$this->directory.'/base', '--head='.$this->directory.'/head', '--host-config='.$this->directory.'/host.local.json'];
    expect(comparisonCli($arguments)->getExitCode())->toBe(1);
    file_put_contents($this->directory.'/head/manifest.json', json_encode(['host_profile' => 'another-machine-with-the-same-hardware', 'host' => $host->host()]));
    $foreign = comparisonCli($arguments);
    expect($foreign->getExitCode())->toBe(2)->and($foreign->getErrorOutput())->toContain('another host profile');
    file_put_contents($this->directory.'/head/manifest.json', json_encode(['host_profile' => $host->id(), 'host' => $host->host()]));
    unlink($this->directory.'/head/D-HISTORY.json');
    expect(comparisonCli($arguments)->getExitCode())->toBe(2);
});

it('refuses cross-host repro evidence even without a host configuration', function (): void {
    $a = ResultFixture::make();
    $b = $a;
    $b['environment']['host']['cpus'] = 28;
    ResultFile::write($this->directory, 'base.json', $a);
    ResultFile::write($this->directory, 'head.json', $b);
    expect(comparisonCli(['--gate=repro', '--base='.$this->directory.'/base.json', '--head='.$this->directory.'/head.json'])->getExitCode())->toBe(2);
});

it('qualifies four selected profiles and rejects a 40 to 44 ms regression below the PR absolute floor', function (): void {
    pairedFixtures($this->directory, array_fill(0, 7, 40.0), array_fill(0, 7, 44.0));
    (new Filesystem)->copyDirectory($this->directory.'/D-HISTORY', $this->directory.'/D-UNREAD');
    foreach (glob($this->directory.'/D-UNREAD/*/*.json') as $path) {
        $r = ResultFile::read($path);
        $r['profile']['id'] = 'D-UNREAD';
        file_put_contents($path, json_encode($r));
    }
    $profiles = 'D-UNREAD,D-REACTION-STORM,D-SEND-MANY,D-HISTORY';
    $qualification = comparisonCli(['--gate=pr', '--policy=qualification', '--threshold=0.05', '--profiles='.$profiles, '--pairs='.$this->directory]);
    expect($qualification->getExitCode())->toBe(1, $qualification->getErrorOutput());
    $report = json_decode($qualification->getOutput(), true);
    expect($report['profiles']['D-UNREAD']['delta_ms'])->toBe(4)
        ->and($report['profiles']['D-UNREAD']['status'])->toBe('FAIL');
    expect(comparisonCli(['--gate=pr', '--profiles='.$profiles, '--pairs='.$this->directory])->getExitCode())->toBe(0);
});

it('rejects invalid paired CLI policy thresholds and profiles without writing output', function (array $arguments): void {
    $process = comparisonCli([...$arguments, '--out='.$this->directory.'/output.json']);
    expect($process->getExitCode())->toBe(2)->and(file_exists($this->directory.'/output.json'))->toBeFalse();
})->with([
    [['--gate=pr', '--policy=unknown']], [['--gate=pr', '--threshold=0.05']],
    [['--gate=pr', '--threshold=garbage']], [['--gate=pr', '--threshold=INF']],
    [['--gate=pr', '--policy=qualification', '--threshold=0.20']],
    [['--gate=pr', '--profiles=D-HISTORY,D-HISTORY']], [['--gate=pr', '--profiles=']],
    [['--gate=pr', '--profiles=H-HISTORY']], [['--gate=pr', '--profiles=NOPE']],
]);

it('validates launcher inputs and revisions before any setup', function (array $env, array $refs, int $exit): void {
    $root = dirname(__DIR__, 3);
    $before = glob($root.'/var/bench/*') ?: [];
    $process = new Process(['bash', $root.'/bench/ci/perf-smoke.sh', ...$refs], env: [
        'BENCH_PHP' => PHP_BINARY, 'BENCH_PREFLIGHT_ONLY' => '1', 'BENCH_POLICY' => 'pr',
        'BENCH_PR_THRESHOLD' => '0.20', 'BENCH_SMOKE_PROFILES' => 'D-SEND-MANY D-HISTORY D-REACTION-STORM',
        'BENCH_CALIBRATION_POLICY' => false, ...$env,
    ]);
    $process->run();
    expect($process->getExitCode())->toBe($exit, $process->getErrorOutput())
        ->and(glob($root.'/var/bench/*') ?: [])->toBe($before);
})->with([
    [[], ['HEAD', 'HEAD', 'aa'], 0],
    [['BENCH_POLICY' => 'qualification', 'BENCH_PR_THRESHOLD' => '0.05', 'BENCH_SMOKE_PROFILES' => 'D-UNREAD D-REACTION-STORM D-SEND-MANY D-HISTORY'], ['be3ca2c3', '9278991e', 'pr'], 0],
    [['BENCH_POLICY' => 'wat'], ['HEAD', 'HEAD', 'pr'], 2],
    [['BENCH_PR_THRESHOLD' => '0.05'], ['HEAD', 'HEAD', 'pr'], 2],
    [['BENCH_PR_THRESHOLD' => 'nan'], ['HEAD', 'HEAD', 'pr'], 2],
    [['BENCH_SMOKE_PROFILES' => 'D-HISTORY D-HISTORY'], ['HEAD', 'HEAD', 'pr'], 2],
    [['BENCH_SMOKE_PROFILES' => ''], ['HEAD', 'HEAD', 'pr'], 2],
    [['BENCH_SMOKE_PROFILES' => 'H-HISTORY'], ['HEAD', 'HEAD', 'pr'], 2],
    [[], ['no-such-revision', 'HEAD', 'pr'], 2],
    [[], ['HEAD', 'HEAD', 'unknown'], 2],
    [[], ['2fe9b154', 'HEAD', 'aa'], 2],
    [[], ['HEAD~1000', 'HEAD', 'pr'], 2],
    [[], ['be32fe4e', 'HEAD', 'pr'], 2],
]);

it('keeps qualification FAIL above noise and permits INCONCLUSIVE only below its strict threshold', function (): void {
    $base = array_fill(0, 7, 40.0);
    expect(Comparison::paired($base, [40.0, 44.0, 48.0, 52.0, 56.0, 60.0, 64.0], 0.05, 'qualification')['status'])->toBe('FAIL')
        ->and(Comparison::paired($base, [28.0, 30.0, 32.0, 41.0, 50.0, 55.0, 60.0], 0.05, 'qualification')['status'])->toBe('INCONCLUSIVE');
});

it('validates a fresh checkout without vendor before any Composer setup', function (): void {
    $root = dirname(__DIR__, 3);
    $checkout = $this->directory.'/fresh';
    mkdir($checkout);
    $files = new Filesystem;
    $files->copyDirectory($root.'/bench/src', $checkout.'/bench/src');
    $files->copyDirectory($root.'/bench/ci', $checkout.'/bench/ci');
    $files->copy($root.'/bench/profiles.json', $checkout.'/bench/profiles.json');
    $files->copy($root.'/composer.json', $checkout.'/composer.json');
    $files->ensureDirectoryExists($checkout.'/bench/bin');
    $files->ensureDirectoryExists($checkout.'/packages/core');
    $files->copy($root.'/bench/bin/direct.php', $checkout.'/bench/bin/direct.php');
    $files->copy($root.'/packages/core/composer.json', $checkout.'/packages/core/composer.json');
    foreach ([['init', '-q'], ['add', 'bench', 'composer.json', 'packages/core/composer.json'],
        ['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', '-c', 'commit.gpgsign=false', 'commit', '-qm', 'Fresh checkout fixture']] as $args) {
        new Process(['git', '-C', $checkout, ...$args])->mustRun();
    }
    expect(file_exists($checkout.'/vendor'))->toBeFalse();
    $env = ['BENCH_PHP' => PHP_BINARY, 'BENCH_PREFLIGHT_ONLY' => '1', 'BENCH_POLICY' => 'qualification',
        'BENCH_PR_THRESHOLD' => '0.05', 'BENCH_SMOKE_PROFILES' => 'D-UNREAD D-REACTION-STORM D-SEND-MANY D-HISTORY',
        'BENCH_CALIBRATION_POLICY' => false];
    $process = new Process(['bash', $checkout.'/bench/ci/perf-smoke.sh', 'HEAD', 'HEAD', 'pr'], env: $env);
    $process->run();
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(file_exists($checkout.'/vendor'))->toBeFalse()->and(file_exists($checkout.'/var'))->toBeFalse();
    foreach ([['BENCH_POLICY' => 'unknown'], ['BENCH_PR_THRESHOLD' => '0.20'], ['BENCH_SMOKE_PROFILES' => 'D-HISTORY D-HISTORY']] as $invalid) {
        $process = new Process(['bash', $checkout.'/bench/ci/perf-smoke.sh', 'HEAD', 'HEAD', 'pr'], env: [...$env, ...$invalid]);
        $process->run();
        expect($process->getExitCode())->toBe(2)->and(file_exists($checkout.'/var'))->toBeFalse();
    }
});
