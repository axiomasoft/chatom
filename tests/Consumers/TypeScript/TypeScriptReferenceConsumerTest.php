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

test('every packed subpath consumer type-checks and keeps its bundle graph', function (): void {
    $root = dirname(__DIR__, 3);
    $receipt = json_decode((string) file_get_contents($root.'/tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json'), true, 512, JSON_THROW_ON_ERROR);
    $consumers = array_map(static fn (string $file): string => basename($file, '.ts'), glob($root.'/tests/Consumers/TypeScript/fixtures/packed/src/*.ts') ?: []);

    expect($consumers)->toContain('headless', 'vue', 'react', 'widget', 'forum', 'forum-vue', 'attachments', 'poll-vue', 'poll-react', 'voice-message-vue', 'voice-message-react')
        ->and(array_keys($receipt['subpaths'] ?? []))->toEqualCanonicalizing($consumers);

    foreach ($receipt['subpaths'] as $consumer => $graph) {
        expect($graph['ok'])->toBeTrue("{$consumer}: ".implode(', ', $graph['violations'] ?? []));
    }

    // Headless entries reach no UI framework, transport or module code.
    foreach (['headless', 'forum', 'attachments'] as $headless) {
        expect($receipt['subpaths'][$headless]['libs'])->toBe([]);
    }
});
