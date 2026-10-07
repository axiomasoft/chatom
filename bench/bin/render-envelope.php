<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Results\Envelope;

$options = getopt('', ['check', 'baselines:', 'doc:']);
$root = dirname(__DIR__, 2);
$directory = (string) ($options['baselines'] ?? $root.'/bench/baselines/ci');
$path = (string) ($options['doc'] ?? $root.'/docs/reference/performance.md');

try {
    $before = (string) file_get_contents($path);
    $after = Envelope::render($before, $directory);

    if (array_key_exists('check', $options)) {
        if ($before !== $after) {
            fwrite(STDERR, "Performance evidence differs; run php bench/bin/render-envelope.php.\n");
            exit(1);
        }
        echo "OK: generated performance evidence matches the host-labelled source.\n";
    } else {
        file_put_contents($path, $after);
        echo "Generated {$path}\n";
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(2);
}
