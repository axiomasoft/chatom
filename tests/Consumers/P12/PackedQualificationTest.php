<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/scripts/p12-candidate-gate.php';

$receipts = dirname(__DIR__, 3).'/tests/Consumers/P12/receipts';
$sumsFile = dirname(__DIR__, 3).'/plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/findings/P12/SHA256SUMS';

/**
 * @return array<string, string>
 */
function p12Sums(string $file): array
{
    $sums = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (preg_match('/^([0-9a-f]{64})\s+(\S+)$/', $line, $match) === 1) {
            $sums[$match[2]] = $match[1];
        }
    }

    return $sums;
}

test('P12.2 packed receipts bind the P12.1 0.5.0 digests', function () use ($receipts, $sumsFile): void {
    $required = [
        'cell-php83-l11-sqlite-core.json',
        'cell-php84-l13-sqlite-core.json',
        'cell-php84-l13-sqlite-batteries.json',
        'cell-php84-l13-sqlite-forum.json',
        'cell-php84-l13-sqlite-voice.json',
        'cell-php84-l13-pgsql-core.json',
        'typescript-forum-npm-pack.json',
        'laravel-comments-php84-l13-sqlite.json',
        'upgrade-php84-l13-sqlite-uuid7.json',
        'mixed-engine050-forum010.json',
        'mysql-unsupported.json',
        'npm-export-map.json',
    ];
    $sums = p12Sums($sumsFile);
    $engine = $sums['php/axioma-studio-chatom-0.5.0.zip'] ?? null;
    $client = $sums['npm/chatom-client-0.5.0.tgz'] ?? null;

    expect($engine)->toBeString()->and($client)->toBeString();

    foreach ($required as $name) {
        $path = $receipts.'/'.$name;
        expect($path)->toBeFile();
        $row = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        expect($row['row_id'])->toBe(basename($name, '.json'))
            ->and($row['status'])->toBe('green');

        if (isset($row['artifact_sha256']['axioma-studio-chatom-0.5.0.zip'])) {
            expect($row['artifact_sha256']['axioma-studio-chatom-0.5.0.zip'])->toBe($engine);
        }

        if (isset($row['artifact_sha256']['chatom-client-0.5.0.tgz'])) {
            expect($row['artifact_sha256']['chatom-client-0.5.0.tgz'])->toBe($client);
        }
    }
});

test('P12.2 proves the vue theme and forum vue subpaths are present in packed artifacts', function () use ($receipts): void {
    $row = json_decode((string) file_get_contents($receipts.'/npm-export-map.json'), true, 512, JSON_THROW_ON_ERROR);
    $forum = null;
    $vue = null;
    foreach ($row['npm'] as $pkg) {
        if ($pkg['name'] === '@chatom/forum') {
            $forum = $pkg;
        }

        if ($pkg['name'] === '@chatom/vue') {
            $vue = $pkg;
        }
    }
    $missing = array_values(array_filter(
        $row['classifications'],
        static fn (array $item): bool => ($item['disposition'] ?? '') === 'packed-missing',
    ));

    $vueTheme = array_values(array_filter(
        $vue['packed_exports'] ?? [],
        static fn (array $item): bool => ($item['export'] ?? '') === './theme/*.css',
    ));

    expect($row['status'])->toBe('green')
        ->and($forum)->not->toBeNull()
        ->and($forum['forum_vue_in_tarball'])->toBeTrue()
        ->and($vue)->not->toBeNull()
        ->and($vueTheme)->toHaveCount(1)
        ->and($vueTheme[0]['targets'][0]['target'])->toBe('./dist/theme/*.css')
        ->and($vueTheme[0]['targets'][0]['in_tarball'])->toBeTrue()
        ->and($missing)->toBeEmpty();
});
