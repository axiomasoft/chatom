<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/scripts/docs-claim-gate.php';

test('current documentation claims bind packed artifacts and pass the release-truth gate', function (): void {
    $root = dirname(__DIR__, 3);
    $result = chatomDocsClaimGateRun($root);

    expect($result['errors'])->toBe([]);
    expect($result['ok'])->toBeTrue();
    expect($result['claims'])->toBeGreaterThan(0);
});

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
