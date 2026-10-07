<?php

declare(strict_types=1);

// Fresh CI validates before Composer exists. Load only the repository-owned policy dependencies.
foreach (['Results/Values', 'Direct/ProfileCatalog', 'Results/Comparison', 'Results/PairedPolicy', 'Results/ResultFile', 'Results/Environment'] as $class) {
    require_once __DIR__.'/../src/'.$class.'.php';
}

use Chatom\Bench\Results\Environment;
use Chatom\Bench\Results\PairedPolicy;
use Chatom\Bench\Results\ResultFile;

try {
    [$script, $base, $head, $mode, $policy, $threshold, $profiles] = $argv;

    if (! in_array($mode, ['pr', 'aa'], true) || ($mode === 'aa' && $policy !== 'pr')) {
        throw new RuntimeException('Mode must be pr or aa; aa uses PR policy.');
    }
    $ids = PairedPolicy::profiles($profiles);

    if ($policy === 'qualification' && getenv('BENCH_CALIBRATION_POLICY')) {
        throw new RuntimeException('Qualification cannot use PR calibration.');
    }

    if ($threshold === '' && $policy === 'pr' && ($path = getenv('BENCH_CALIBRATION_POLICY'))) {
        $calibration = ResultFile::read($path);

        if (($calibration['host'] ?? null) !== Environment::host()) {
            throw new RuntimeException('Calibration belongs to another host.');
        }

        if (! isset($calibration['relative_threshold'])) {
            throw new RuntimeException('Calibration policy lacks relative_threshold.');
        }
        $threshold = $calibration['relative_threshold'];
    }
    $threshold = PairedPolicy::threshold($policy, $threshold === '' ? null : $threshold);
    $root = dirname(__DIR__, 2);
    /** @param list<string> $arguments */
    $git = static function (array $arguments) use ($root): string {
        $process = proc_open(['git', '-C', $root, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start read-only Git preflight.');
        }
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('Git preflight failed: '.trim((string) $error));
        }

        return (string) $output;
    };
    $resolve = static fn (string $ref): string => trim($git(['rev-parse', '--verify', '--end-of-options', $ref.'^{commit}']));
    $base = $resolve($base);
    $head = $resolve($head);

    if ($mode === 'aa' && $base !== $head) {
        throw new RuntimeException('A/A requires identical revisions.');
    }

    if ($mode === 'aa' && $head !== $resolve('HEAD')) {
        throw new RuntimeException('A/A uses the current checkout; revision must be HEAD.');
    }

    if ($mode === 'pr') {
        // Resolve the PR base before setup, retaining ordinary merge-base semantics.
        $base = trim($git(['merge-base', $base, $head]));
    }
    foreach (array_unique([$base, $head]) as $revision) {
        foreach (['bench/bin/direct.php', 'bench/src/Direct/DirectApplication.php', 'composer.json', 'packages/core/composer.json'] as $file) {
            $git(['cat-file', '-e', $revision.':'.$file]);
        }
        $composer = json_decode($git(['show', $revision.':composer.json']), true, flags: JSON_THROW_ON_ERROR);

        if (($composer['autoload-dev']['psr-4']['Chatom\\Bench\\'] ?? null) !== 'bench/src/') {
            throw new RuntimeException('Revision is incompatible with the shared bench harness autoload.');
        }
    }
    echo $base."\n".$head."\n".$threshold."\n".implode(',', $ids)."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Bench preflight refused: '.$exception->getMessage()."\n");
    exit(2);
}
