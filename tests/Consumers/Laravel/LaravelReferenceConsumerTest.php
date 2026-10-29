<?php

declare(strict_types=1);

test('the packed Laravel comments receipt is green and bound to the core consumer cell', function (): void {
    $root = dirname(__DIR__, 3);
    $version = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR)['extra']['chatom']['packages']['core'];
    $archive = 'axiomasoft-chatom-'.$version.'.zip';
    $receiptRoot = getenv('CONSUMER_LARAVEL_RECEIPTS_ROOT') ?: $root.'/tests/Consumers/Laravel/receipts';
    $coreRoot = getenv('CONSUMER_RECEIPTS_ROOT') ?: $root.'/tests/Consumer/receipts';
    $receiptFile = $receiptRoot.'/laravel-comments-php84-l13-sqlite.json';
    $p09File = $coreRoot.'/cell-php84-l13-sqlite-core.json';

    expect($receiptFile)->toBeFile();
    expect($p09File)->toBeFile();

    $receipt = json_decode((string) file_get_contents($receiptFile), true, 512, JSON_THROW_ON_ERROR);
    $p09 = json_decode((string) file_get_contents($p09File), true, 512, JSON_THROW_ON_ERROR);

    expect($receipt['status'])->toBe('green')
        ->and($receipt['expect'])->toBe('green')
        ->and($receipt['p09_cell'])->toBe('cell-php84-l13-sqlite-core')
        ->and($receipt['artifact_sha256'][$archive])->toBeString()->toHaveLength(64)
        ->and($receipt['p09_core_sha256'])->toBe($p09['artifact_sha256'][$archive])
        ->and($receipt['p09_core_match'])->toBeTrue()
        ->and($receipt['source_sha256']['axiomasoft/chatom'])->toBe($p09['source_sha256']['axiomasoft/chatom'])
        ->and($receipt['report']['optional_absent']['no_delivery_runtime'])->toBeTrue()
        ->and($receipt['report']['ux01']['php_send'])->toBeTrue()
        ->and($receipt['report']['ux01']['http_send'])->toBeTrue()
        ->and($receipt['report']['ux03']['http_isolated'])->toBeTrue()
        ->and($receipt['report']['ux03']['cache_keys_distinct'])->toBeTrue()
        ->and($receipt['report']['ux05']['pipe'])->toBe('blocked_comment')
        ->and($receipt['report']['install']['engine_dist'])->toBe('zip')
        ->and($receipt['report']['install']['config_cached'])->toBeTrue()
        ->and($receipt['report']['install']['routes_cached'])->toBeTrue();
});
