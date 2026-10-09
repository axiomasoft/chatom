<?php

declare(strict_types=1);

use Chatom\Bench\Results\Comparison;
use Chatom\Bench\Results\QualificationEvidence;
use Symfony\Component\Process\Process;

function qualificationReport(float $head = 40.0, string $policy = 'qualification'): array
{
    $baseCommit = str_repeat('a', 40);
    $headCommit = str_repeat('b', 40);
    $profiles = [];
    $threshold = $policy === 'qualification' ? 0.05 : 0.20;
    foreach (QualificationEvidence::PROFILES as $id) {
        $a = array_fill(0, 7, 40.0);
        $b = array_fill(0, 7, $head);
        $profiles[$id] = [...Comparison::paired($a, $b, $threshold, $policy), 'base_p95_ms' => $a, 'head_p95_ms' => $b,
            'commits' => [$baseCommit, $headCommit], 'outcomes' => array_fill(0, 7, ['base' => null, 'head' => null])];
    }

    return ['gate' => 'pr', 'policy' => $policy, 'threshold' => $threshold, 'exit' => reset($profiles)['exit'], 'selected_profiles' => QualificationEvidence::PROFILES, 'profiles' => $profiles];
}

it('accepts consistent four-profile evidence and PR absolute-floor policy', function (): void {
    QualificationEvidence::check(qualificationReport(), 0, 'qualification', str_repeat('a', 40), str_repeat('b', 40));
    QualificationEvidence::check(qualificationReport(44.0, 'pr'), 0, 'pr', str_repeat('a', 40), str_repeat('b', 40));
    expect(fn () => QualificationEvidence::check(qualificationReport(44.0), 1, 'qualification', str_repeat('a', 40), str_repeat('b', 40)))
        ->toThrow(RuntimeException::class, 'regression');
});

it('rejects forged deferred qualification evidence', function (string $mutation): void {
    $r = qualificationReport();
    $id = 'D-UNREAD';
    match ($mutation) {
        'gate' => $r['gate'] = 'repro', 'policy' => $r['policy'] = 'pr', 'threshold' => $r['threshold'] = 0.20,
        'missing' => $r['profiles'] = array_slice($r['profiles'], 1),
        'extra' => $r['profiles']['D-SWEEP'] = $r['profiles'][$id],
        'commits' => $r['profiles'][$id]['commits'][1] = str_repeat('c', 40),
        'exit' => $r['exit'] = 78,
        'ratio' => $r['profiles'][$id]['ratio'] = 1.10,
        'pairs' => $r['profiles'][$id]['head_p95_ms'] = [40.0],
        'pass-above-threshold' => $r['profiles'][$id]['head_p95_ms'] = array_fill(0, 7, 44.0),
        'status' => $r['profiles'][$id]['status'] = 'INCONCLUSIVE',
        'outcomes' => $r['profiles'][$id]['outcomes'] = [],
        default => null,
    };
    expect(fn () => QualificationEvidence::check($r, 0, 'qualification', str_repeat('a', 40), str_repeat('b', 40)))->toThrow(RuntimeException::class);
})->with(['gate', 'policy', 'threshold', 'missing', 'extra', 'commits', 'exit', 'ratio', 'pairs', 'pass-above-threshold', 'status', 'outcomes']);

it('rejects numerically consistent PASS at the qualification threshold', function (): void {
    $r = qualificationReport(44.0);
    $r['exit'] = 0;
    foreach ($r['profiles'] as &$report) {
        $report['exit'] = 0;
        $report['status'] = 'PASS';
    }
    unset($report);
    expect(fn () => QualificationEvidence::check($r, 0, 'qualification', str_repeat('a', 40), str_repeat('b', 40)))
        ->toThrow(RuntimeException::class, 'inconsistent status');
});

it('checks actual comparator exit and Git revisions through the qualification CLI', function (): void {
    // HEAD is the only revision a shallow CI checkout is guaranteed to have.
    $root = dirname(__DIR__, 3);
    $git = new Process(['git', '-C', $root, 'rev-parse', 'HEAD']);
    $git->mustRun();
    $head = trim($git->getOutput());
    $r = qualificationReport();
    foreach ($r['profiles'] as &$report) {
        $report['commits'] = [$head, $head];
    }
    unset($report);
    $path = tempnam(sys_get_temp_dir(), 'qualification-cli-');
    $receipt = tempnam(sys_get_temp_dir(), 'qualification-exit-');

    try {
        file_put_contents($path, json_encode($r));
        file_put_contents($receipt, "0\n");
        $command = [PHP_BINARY, $root.'/bench/bin/check-qualification.php', $path, $receipt, 'qualification', 'HEAD', 'HEAD'];
        $process = new Process($command);
        $process->run();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        file_put_contents($receipt, "78\n");
        $process->run();
        expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('real exit');
        file_put_contents($receipt, "0\n");
        $r['profiles']['D-UNREAD']['commits'] = [str_repeat('a', 40), $head];
        file_put_contents($path, json_encode($r));
        $process->run();
        expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('revisions');
    } finally {
        unlink($path);
        unlink($receipt);
    }
});
