<?php

declare(strict_types=1);

test('the packed TypeScript and forum receipt is green', function (): void {
    $root = dirname(__DIR__, 3);
    $receiptFile = $root.'/tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json';

    expect($receiptFile)->toBeFile();

    $receipt = json_decode((string) file_get_contents($receiptFile), true, 512, JSON_THROW_ON_ERROR);

    expect($receipt['status'])->toBe('green')
        ->and($receipt['expect'])->toBe('green')
        ->and($receipt['report']['exports']['esm_chatom_client'])->toBeTrue()
        ->and($receipt['report']['exports']['core_single_instance'])->toBeTrue()
        ->and($receipt['report']['exports']['esm_chatom_forum'])->toBeTrue()
        ->and($receipt['report']['exports']['esm_only'])->toBeTrue()
        ->and($receipt['report']['ux02']['reconnect_recovered'])->toBeTrue()
        ->and($receipt['report']['ux02']['optimistic_send'])->toBeTrue()
        ->and($receipt['report']['ux02']['retry'])->toBeTrue()
        ->and($receipt['report']['ux02']['revoked_cleared'])->toBeTrue()
        ->and($receipt['report']['ux02']['gap_observed'])->toBeTrue()
        ->and($receipt['report']['ux03']['store_isolated'])->toBeTrue()
        ->and($receipt['report']['ux04']['topic'])->toBeTrue()
        ->and($receipt['report']['ux04']['vote'])->toBeTrue()
        ->and($receipt['report']['ux04']['accepted_answer'])->toBeTrue()
        ->and($receipt['report']['ux04']['moderation'])->toBeTrue()
        ->and($receipt['report']['ux04']['server_evidence'])->toBe('packages/core/modules/forum/tests/Feature');
});
