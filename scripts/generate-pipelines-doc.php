<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$path = $root.'/docs/advanced/pipelines.md';
$document = (string) file_get_contents($path);
$begin = '<!-- chatom:pipelines -->';
$end = '<!-- /chatom:pipelines -->';
$start = strpos($document, $begin);
$finish = strpos($document, $end);

if ($start === false || $finish === false || $finish < $start) {
    fwrite(STDERR, "pipelines-doc: missing or invalid generated block markers\n");
    exit(1);
}

// The graph is the core-only one (packages/core/testbench.yaml). Testbench treats its working directory as a package
// with its own vendor/, which a monorepo checkout does not have, so the core configuration runs from a scratch
// directory whose vendor/ links the root one.
$workdir = sys_get_temp_dir().'/chatom-pipelines-'.getmypid();
@mkdir($workdir);
// Companion providers are auto-discovered from the root vendor/; the core graph excludes them.
file_put_contents($workdir.'/testbench.yaml', file_get_contents($root.'/packages/core/testbench.yaml')."dont-discover:\n  - '*'\n");
@symlink($root.'/vendor', $workdir.'/vendor');
$process = new Process([PHP_BINARY, $root.'/vendor/bin/testbench', 'chatom:pipelines'], $workdir);
$process->run();
@unlink($workdir.'/vendor');
@unlink($workdir.'/testbench.yaml');
@rmdir($workdir);

if (! $process->isSuccessful()) {
    fwrite(STDERR, $process->getErrorOutput().$process->getOutput());
    exit(1);
}

$graph = trim($process->getOutput());
$operations = [];

foreach (explode("\n", $graph) as $line) {
    $operation = strtok($line, ' ');

    if (is_string($operation) && $operation !== '') {
        $operations[$operation] = true;
    }
}

if (count($operations) !== 20) {
    fwrite(STDERR, 'pipelines-doc: expected 20 operations, found '.count($operations)."\n");
    exit(1);
}

$generated = $begin."\n\n```text\n".$graph."\n```\n\n".$end;
$next = substr($document, 0, $start).$generated.substr($document, $finish + strlen($end));

if ($next === $document) {
    echo "pipelines-doc: current\n";
    exit(0);
}

if (in_array('--check', $argv, true)) {
    fwrite(STDERR, "pipelines-doc: stale docs/advanced/pipelines.md\n");
    exit(1);
}

file_put_contents($path, $next);
echo "pipelines-doc: updated docs/advanced/pipelines.md\n";
