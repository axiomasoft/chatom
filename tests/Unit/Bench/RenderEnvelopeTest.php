<?php

declare(strict_types=1);

use Chatom\Bench\Results\Envelope;
use Symfony\Component\Process\Process;

it('reproduces the checked-in host-labelled historical evidence', function (): void {
    $root = dirname(__DIR__, 3);
    $document = (string) file_get_contents($root.'/docs/reference/performance.md');
    expect(Envelope::render($document, $root.'/bench/baselines/ci'))->toBe($document)
        ->and($document)->toContain('Xeon', '1974767b836fbf1800e651e4faa7fdd0a07938d1', '2026-10-06');
});

it('publishes no numbers for a profile with an unstable secondary operation', function (): void {
    $blocks = Envelope::blocks(dirname(__DIR__, 3).'/bench/baselines/ci');
    preg_match('/^\| D-HISTORY .*$/m', $blocks['performance'], $matches);
    expect($matches[0])->toContain('| — | — | — | — | — | unstable |');
});

it('fails check when a generated numeric claim drifts and repairs it only in render mode', function (): void {
    $root = dirname(__DIR__, 3);
    $path = tempnam(sys_get_temp_dir(), 'chatom-envelope-');

    try {
        $document = (string) file_get_contents($root.'/docs/reference/performance.md');
        $mutated = preg_replace('/(\| D-SEND-MANY \/ send \| )[^|]+/', '$1999.000 ', $document, 1);
        file_put_contents($path, $mutated);
        $check = new Process([PHP_BINARY, $root.'/bench/bin/render-envelope.php', '--check', '--doc='.$path]);
        $check->run();
        expect($check->getExitCode())->toBe(1)
            ->and(file_get_contents($path))->toBe($mutated);
        $render = new Process([PHP_BINARY, $root.'/bench/bin/render-envelope.php', '--doc='.$path]);
        $render->run();
        expect($render->getExitCode())->toBe(0)->and(file_get_contents($path))->toBe($document);
    } finally {
        unlink($path);
    }
});

it('rejects missing or duplicate generated markers', function (string $document): void {
    Envelope::render($document, dirname(__DIR__, 3).'/bench/baselines/ci');
})->with(['missing' => ['# no markers'], 'duplicate' => ['<!-- generated:performance-metadata --><!-- generated:performance-metadata --><!-- /generated:performance-metadata -->']])
    ->throws(RuntimeException::class, 'generated markers');

it('preserves failed historical sweep timing without publishing a successful budget', function (): void {
    $blocks = Envelope::blocks(dirname(__DIR__, 3).'/bench/baselines/ci');
    preg_match('/^\| D-SWEEP .*$/m', $blocks['performance'], $row);
    preg_match('/^\| D-SWEEP .*$/m', $blocks['performance-budgets'], $budget);
    expect($row[0])->toContain('4445.757', 'failed cleanup / pending 1000')
        ->and($budget[0])->toContain('failed cleanup / pending 1000')->not->toContain('5557.196');
});
