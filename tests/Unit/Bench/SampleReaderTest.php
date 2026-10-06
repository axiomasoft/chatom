<?php

declare(strict_types=1);

use Chatom\Bench\Direct\SampleReader;

function sampleDir(array $files): string
{
    $directory = sys_get_temp_dir().'/bench-samples-'.uniqid();
    mkdir($directory, 0777, true);

    foreach ($files as $name => $lines) {
        file_put_contents("{$directory}/{$name}", implode("\n", array_map(static fn (array $l): string => json_encode($l), $lines))."\n");
    }

    return $directory;
}

it('merges the sample files of every worker', function (): void {
    $directory = sampleDir([
        'w0.ndjson' => [['op' => 'send', 'ms' => 1.5, 'ok' => true], ['op' => 'send', 'ms' => 2, 'ok' => false]],
        'w1.ndjson' => [['op' => 'history', 'ms' => 0.25, 'ok' => true]],
        'w0.ok' => [],
    ]);

    $samples = SampleReader::readDir($directory);

    expect($samples)->toHaveCount(3)
        ->and($samples[0])->toBe(['op' => 'send', 'ms' => 1.5, 'ok' => true])
        ->and($samples[1]['ok'])->toBeFalse()
        ->and($samples[2]['op'])->toBe('history');
});

it('returns nothing for an empty directory', function (): void {
    expect(SampleReader::readDir(sampleDir([])))->toBe([]);
});

it('digests the raw samples and notices a change', function (): void {
    $directory = sampleDir(['w0.ndjson' => [['op' => 'send', 'ms' => 1, 'ok' => true]]]);
    $first = SampleReader::digest($directory);

    expect(SampleReader::digest($directory))->toBe($first)->and($first)->toHaveLength(64);

    file_put_contents("{$directory}/w0.ndjson", json_encode(['op' => 'send', 'ms' => 2, 'ok' => true])."\n", FILE_APPEND);

    expect(SampleReader::digest($directory))->not->toBe($first);
});
