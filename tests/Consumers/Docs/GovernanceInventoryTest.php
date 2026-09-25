<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/scripts/docs-claim-gate.php';

test('governance inventory has a file or an omission reason', function (): void {
    $root = dirname(__DIR__, 3);
    $inventory = chatomDocsLoadJson($root.'/tests/Consumers/Docs/governance-inventory.json');

    expect($inventory['schema_version'])->toBe('chatom-governance-inventory/v1');
    expect($inventory['present'])->not->toBeEmpty();
    expect($inventory['omitted'])->not->toBeEmpty();

    foreach ($inventory['present'] as $relative) {
        expect(is_file($root.'/'.$relative))->toBeTrue();
    }

    foreach ($inventory['omitted'] as $row) {
        expect($row['path'] ?? '')->not->toBe('');
        expect($row['reason'] ?? '')->not->toBe('');
        expect(is_file($root.'/'.$row['path']))->toBeFalse();
    }
});
