<?php

declare(strict_types=1);

/**
 * `php bench/bin/compare.php --gate=repro --base=<result.json> --head=<result.json>`
 * repro: |median p95 of the primary operation (head) / (base) − 1| ≤ 15%. The `pr` and `nightly` gates arrive with P11.5.
 */
require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Results\HostProfile;
use Chatom\Bench\Results\Percentiles;
use Chatom\Bench\Results\ResultFile;

$options = getopt('', ['gate:', 'base:', 'head:', 'host-config:']);
$gate = $options['gate'] ?? '';

if ($gate !== 'repro') {
    fwrite(STDERR, "gate [{$gate}] is not implemented yet (only repro)\n");
    exit(2);
}

$hostProfile = isset($options['host-config'])
    ? HostProfile::read((string) $options['host-config'])
    : null;

/** @return array{op: string, p95: float} */
$primary = static function (string $path) use ($hostProfile): array {
    $result = ResultFile::read($path);

    if ($hostProfile instanceof HostProfile && ($violations = $hostProfile->resultViolations($result)) !== []) {
        fwrite(STDERR, "{$path}: ".implode('; ', $violations)."\n");
        exit(2);
    }

    $op = (string) $result['profile']['params']['primary_op'];
    $p95 = array_map(static fn (array $rep): float => (float) $rep['latency_ms'][$op]['p95'], array_values(array_filter($result['reps'], static fn (array $rep): bool => isset($rep['latency_ms'][$op]))));

    if ($p95 === []) {
        fwrite(STDERR, "{$path}: no p95 for primary op [{$op}]\n");
        exit(2);
    }

    return ['op' => $op, 'p95' => Percentiles::median($p95)];
};

$base = $primary((string) ($options['base'] ?? ''));
$head = $primary((string) ($options['head'] ?? ''));
$delta = $head['p95'] / max(1e-9, $base['p95']) - 1;
printf("%s: base p95 %.3f ms, head p95 %.3f ms, delta %+.1f%% (limit 15%%)\n", $base['op'], $base['p95'], $head['p95'], $delta * 100);
exit(abs($delta) <= 0.15 ? 0 : 1);
