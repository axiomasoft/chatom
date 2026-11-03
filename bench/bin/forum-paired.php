<?php

declare(strict_types=1);

/** Bounded local observations and calibrated timing checks, never a load benchmark. */
require dirname(__DIR__, 2).'/vendor/autoload.php';
require_once dirname(__DIR__, 2).'/scripts/measure-package-budgets.php';

use Chatom\Bench\Results\PairedPolicy;
use Illuminate\Foundation\Auth\User;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
$started = hrtime(true);
$run = static function (array $command) use ($root): string {
    $process = new Process($command, $root);
    $process->setTimeout(120);
    $process->mustRun();

    return $process->getOutput();
};

try {
    $output = $argv[3] ?? throw new RuntimeException('Usage: forum-paired.php <base-ref> <candidate-ref> <new-var-directory> [calibration|qualification] [calibration-bundle]');
    $mode = $argv[4] ?? 'observation';

    if (! in_array($mode, ['observation', 'calibration', 'qualification'], true)) {
        throw new RuntimeException('Unknown Forum pair mode');
    }
    $calibrationPath = isset($argv[5]) ? realpath($argv[5]) : null;

    if ($mode === 'qualification' && ! is_string($calibrationPath)) {
        throw new RuntimeException('Qualification requires an existing calibration bundle');
    }
    $output = str_starts_with($output, '/') ? $output : $root.'/'.$output;

    if (! str_starts_with($output, $root.'/var/') || str_contains($output, '..') || file_exists($output)) {
        throw new RuntimeException('Use a new directory under var/; prior observations are immutable.');
    }
    $shas = [];
    foreach (['base' => $argv[1] ?? '', 'candidate' => $argv[2] ?? ''] as $side => $ref) {
        if (! preg_match('/^[a-zA-Z0-9._\/-]+$/', $ref) || str_starts_with($ref, '-')) {
            throw new RuntimeException('Invalid Git ref');
        }
        $shas[$side] = trim($run(['git', 'rev-parse', '--verify', $ref.'^{commit}']));
    }

    if ($mode === 'calibration' && $shas['base'] !== $shas['candidate']) {
        throw new RuntimeException('A/A calibration requires identical commits');
    }

    if ($mode === 'qualification') {
        $calibration = json_decode(file_get_contents($calibrationPath), true, flags: JSON_THROW_ON_ERROR);
        $result = packageBudgetForumTiming($calibration, dirname($calibrationPath));

        if (($calibration['mode'] ?? null) !== 'calibration' || $result['exit'] !== 0) {
            throw new RuntimeException('A/A calibration did not pass; retain evidence and resolve before measuring qualification');
        }
    }
    mkdir($output, 0755, true);
    $sources = [];
    foreach ($shas as $side => $sha) {
        $snapshot = $output.'/'.$side;
        mkdir($snapshot);
        $archive = $run(['git', 'archive', '--format=tar', $sha, 'packages/core', 'packages/forum', 'packages/testkit']);
        file_put_contents($snapshot.'/source.tar', $archive);
        new PharData($snapshot.'/source.tar')->extractTo($snapshot);
        $sources[$side] = ['source_sha' => $sha, 'archive_sha256' => hash('sha256', $archive)];
        foreach (['core', 'forum', 'testkit'] as $slug) {
            $sources[$side]['trees'][$slug] = trim($run(['git', 'rev-parse', $sha.':packages/'.$slug]));
        }
    }
    $bundle = ['schema' => $mode === 'observation' ? 'chatom.forum-paired/v1' : 'chatom.forum-paired/v2', 'sources' => $sources,
        'harness' => ['collector_sha256' => hash_file('sha256', __FILE__), 'probe_sha256' => hash_file('sha256', __DIR__.'/forum-sample.php')],
        'environment' => ['php' => PHP_VERSION, 'host' => hash('sha256', php_uname()), 'dependencies' => hash_file('sha256', $root.'/composer.lock'),
            'database' => 'isolated SQLite :memory:', 'cache' => 'fresh Testbench per sample; one read warm-up', 'profile' => 'core+forum; testkit harness only'],
        'protocol' => ['order' => packageBudgetForumOrder($mode === 'observation' ? 3 : 7), 'topics' => 4, 'read_limits' => [1, 4],
            'reads_per_limit' => 3, 'rerank_chunk' => 2, 'relay_limit' => 12, 'sleep' => 0,
            'timing_threshold' => $mode === 'observation' ? null : PairedPolicy::threshold('qualification')], 'receipts' => []];

    if ($mode !== 'observation') {
        $bundle['mode'] = $mode;
    }

    if ($mode === 'qualification') {
        $bundle['calibration'] = ['path' => $calibrationPath, 'sha256' => hash_file('sha256', $calibrationPath), 'digest' => $calibration['digest']];

        if ($bundle['sources']['base'] !== $calibration['sources']['base']
            || $bundle['environment'] !== $calibration['environment'] || $bundle['harness'] !== $calibration['harness']) {
            throw new RuntimeException('Calibration source/environment/harness changed; qualification was not started');
        }
    }
    foreach ($bundle['protocol']['order'] as $index => $side) {
        $input = ['snapshot' => $output.'/'.$side, 'source_sha' => $shas[$side]];
        $command = [PHP_BINARY, '-d', 'opcache.enable_cli=0', $root.'/scripts/with-clean-testbench.php', __DIR__.'/forum-sample.php', base64_encode(json_encode($input, JSON_THROW_ON_ERROR))];
        $process = new Process($command, $root, ['AUTH_MODEL' => User::class]);
        $process->setTimeout(120);
        $sampleStarted = hrtime(true);
        $exit = $process->run();
        $name = sprintf('%02d-%s', $index + 1, $side);
        file_put_contents($output.'/'.$name.'.json', $process->getOutput());
        file_put_contents($output.'/'.$name.'.stderr', $process->getErrorOutput());
        $bundle['receipts'][] = ['side' => $side, 'source_sha' => $shas[$side], 'command' => $command, 'exit' => $exit, 'skips' => 0,
            'elapsed_seconds' => (hrtime(true) - $sampleStarted) / 1e9,
            'output' => ['path' => $name.'.json', 'sha256' => hash('sha256', $process->getOutput())],
            'stderr' => ['path' => $name.'.stderr', 'sha256' => hash('sha256', $process->getErrorOutput())]];
        file_put_contents($output.'/bundle.json', json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        if ($exit !== 0) {
            throw new RuntimeException('Probe runner failed at '.$name.'; inspect saved stdout/stderr before classifying a product failure.');
        }
    }
    $bundle['elapsed_seconds'] = (hrtime(true) - $started) / 1e9;
    $bundle['digest'] = hash('sha256', packageBudgetJson($bundle));
    file_put_contents($output.'/bundle.json', json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    $findings = packageBudgetForumPair($bundle, $output);

    if ($findings !== []) {
        throw new RuntimeException(implode("\n", $findings));
    }

    if ($mode !== 'observation') {
        $result = packageBudgetForumTiming($bundle, $output, $calibrationPath);
        file_put_contents($output.'/timing-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        echo $result['status'].' '.$output.'/timing-result.json; local Forum '.$mode.' only'."\n";
        exit($result['exit']);
    }
    echo 'OBSERVED '.$output.'/bundle.json; no qualified timing threshold, no qualification claim'."\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
