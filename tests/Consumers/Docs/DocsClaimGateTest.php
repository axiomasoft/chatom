<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/scripts/docs-claim-gate.php';

test('current documentation claims bind packed artifacts and pass the release-truth gate', function (): void {
    $root = dirname(__DIR__, 3);
    $result = chatomDocsClaimGateRun($root);

    expect($result['errors'])->toBe([]);
    expect($result['ok'])->toBeTrue();
    expect($result['claims'])->toBeGreaterThan(0);
})->skip('retired by P02.1');

test('deliberately broken command, import, link and target-as-current are detected', function (): void {
    $root = dirname(__DIR__, 3);
    $result = chatomDocsNegativeControls($root);

    expect($result['errors'])->toBe([]);
    expect($result['ok'])->toBeTrue();
});

test('API-reference inputs are a subset of the P07 public inventory', function (): void {
    $root = dirname(__DIR__, 3);
    $inputs = chatomDocsLoadJson($root.'/tests/Consumers/Docs/api-reference-inputs.json');
    $snapshot = require $root.'/tests/Arch/__snapshots__/api-surface.snapshot.php';

    expect($inputs['source'])->toContain('not src globs');
    foreach ($inputs['php']['contracts'] as $fqcn) {
        expect($snapshot['contracts'])->toHaveKey($fqcn);
    }
    expect($inputs['php']['facade_methods'])->toContain('channels');
    expect($inputs['php']['facade_methods'])->toContain('readReceipts');
    expect(array_column($inputs['packages'], 'name'))->toContain('axioma-studio/chatom');
    expect(array_column($inputs['packages'], 'name'))->not->toContain('axioma-studio/chatom-core');
    expect($inputs['ts_exports'])->toContain('ChatomClient');
});

test('packed P12 core and reference-consumer receipts must refer to the archived candidate', function (): void {
    $root = dirname(__DIR__, 3);
    $packed = chatomDocsLoadJson($root.'/tests/Consumers/P12/receipts/cell-php84-l13-sqlite-core.json');
    $consumer = chatomDocsLoadJson($root.'/tests/Consumers/P12/receipts/laravel-comments-php84-l13-sqlite.json');
    $archive = 'axioma-studio-chatom-0.5.0.zip';

    expect($consumer['artifact_sha256'][$archive])->toBe($packed['artifact_sha256'][$archive])
        ->and($consumer['candidate_version'])->toBe('0.5.0')
        ->and($packed['candidate_version'])->toBe('0.5.0');
});

test('archived packed consistency preserves frozen evidence independently of live source changes', function (): void {
    $root = dirname(__DIR__, 3);
    $scratch = sys_get_temp_dir().'/chatom-docs-archive-'.bin2hex(random_bytes(8));
    $paths = [
        'tests/Consumers/P12/receipts/cell-php84-l13-sqlite-core.json',
        'tests/Consumers/P12/receipts/laravel-comments-php84-l13-sqlite.json',
        'plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/findings/P12/candidate-manifest.json',
    ];

    try {
        foreach ($paths as $path) {
            if (! is_dir(dirname($scratch.'/'.$path))) {
                mkdir(dirname($scratch.'/'.$path), 0777, true);
            }
            copy($root.'/'.$path, $scratch.'/'.$path);
        }
        mkdir($scratch.'/packages/core', 0777, true);
        file_put_contents($scratch.'/packages/core/composer.json', '{"name":"changed/live-source"}');
        expect(chatomDocsCheckArchivedPackedConsistency($scratch))->toBe([]);
        $path = $scratch.'/'.$paths[0];
        $packed = chatomDocsLoadJson($path);
        $packed['artifact_sha256']['axioma-studio-chatom-0.5.0.zip'] = str_repeat('0', 64);
        file_put_contents($path, json_encode($packed, JSON_THROW_ON_ERROR));
        expect(chatomDocsCheckArchivedPackedConsistency($scratch))->not->toBeEmpty();
    } finally {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($scratch);
    }
});
