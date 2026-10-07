<?php

declare(strict_types=1);
require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Results\QualificationEvidence;
use Chatom\Bench\Results\ResultFile;
use Symfony\Component\Process\Process;

try {
    if (count($argv) !== 6) {
        throw new RuntimeException('usage: check-qualification.php comparison.json comparison-exit.txt pr|qualification base-ref head-ref');
    }
    $exit = trim((string) file_get_contents($argv[2]));

    if (! in_array($exit, ['0', '1', '78'], true)) {
        throw new RuntimeException('Missing or invalid actual comparator exit.');
    }
    $revisions = [];
    foreach ([$argv[4], $argv[5]] as $ref) {
        $process = new Process(['git', '-C', dirname(__DIR__, 2), 'rev-parse', '--verify', '--end-of-options', $ref.'^{commit}']);
        $process->mustRun();
        $revisions[] = trim($process->getOutput());
    }
    QualificationEvidence::check(ResultFile::read($argv[1]), (int) $exit, $argv[3], ...$revisions);
    echo "OK: verdict, actual exit, policy, threshold, four profiles and commits agree.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
