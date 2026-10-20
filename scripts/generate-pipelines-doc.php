<?php

declare(strict_types=1);

use Chatom\Operations\Pipeline\CoreStages;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$path = $root.'/docs/advanced/pipelines.md';
$document = (string) file_get_contents($path);
$begin = '<!-- chatom:pipelines -->';
$end = '<!-- /chatom:pipelines -->';
$start = strpos($document, $begin);
$finish = strpos($document, $end);
$anchorsBegin = '<!-- chatom:core-stages -->';
$anchorsEnd = '<!-- /chatom:core-stages -->';
$anchorsStart = strpos($document, $anchorsBegin);
$anchorsFinish = strpos($document, $anchorsEnd);

if ($start === false || $finish === false || $finish < $start || $anchorsStart === false || $anchorsFinish === false || $anchorsFinish < $anchorsStart) {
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
$placements = [];

foreach (explode("\n", $graph) as $line) {
    $columns = preg_split('/\s+/', trim($line), 4);

    if (count($columns) !== 4) {
        fwrite(STDERR, "pipelines-doc: invalid pipeline row: {$line}\n");
        exit(1);
    }

    [$operation, $phase, $id] = $columns;
    $operations[$operation] = true;
    $placements[$id][$phase][] = $operation;
}

if (count($operations) !== 20) {
    fwrite(STDERR, 'pipelines-doc: expected 20 operations, found '.count($operations)."\n");
    exit(1);
}

$generated = $begin."\n\n```text\n".$graph."\n```\n\n".$end;
$next = substr($document, 0, $start).$generated.substr($document, $finish + strlen($end));

$table = ['| Constant | Stage ID | Phase | Operations |', '| --- | --- | --- | --- |'];
$constants = (new ReflectionClass(CoreStages::class))->getConstants(ReflectionClassConstant::IS_PUBLIC);
ksort($constants);

foreach ($constants as $name => $id) {
    if (! isset($placements[$id]) || ! in_array($id, CoreStages::all(), true)) {
        fwrite(STDERR, "pipelines-doc: core anchor {$name} ({$id}) is not in the compiled graph or CoreStages::all()\n");
        exit(1);
    }

    foreach ($placements[$id] as $phase => $ids) {
        sort($ids);
        $operationList = count($ids) === count($operations) ? 'All core operations' : '`'.implode('`, `', $ids).'`';
        $table[] = "| `CoreStages::{$name}` | `{$id}` | `{$phase}` | {$operationList} |";
    }
}

$anchorsStart = strpos($next, $anchorsBegin);
$anchorsFinish = strpos($next, $anchorsEnd);
$generatedAnchors = $anchorsBegin."\n\n".implode("\n", $table)."\n\n".$anchorsEnd;
$next = substr($next, 0, $anchorsStart).$generatedAnchors.substr($next, $anchorsFinish + strlen($anchorsEnd));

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
