<?php

declare(strict_types=1);

use Chatom\Configuration\ConfigurationCompiler;
use Chatom\Contracts\Operations\OperationReceiptStore;
use Chatom\Enums\Operations\ReceiptCode;
use Chatom\Exceptions\Operations\UnknownFingerprintVersionException;
use Chatom\Models\Operations\OperationReceipt;
use Chatom\Operations\FingerprintVersions;
use Chatom\Operations\OperationFingerprint;
use Chatom\Operations\ReceiptCompletion;
use Chatom\Operations\ReceiptIntent;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('replays a stored version 1 digest and rejects an unknown version without writing', function (): void {
    $store = app(OperationReceiptStore::class);
    $panel = versionPanel();
    $intent = versionIntent(key: 'version-key', body: 'stable');

    $created = $store->execute(
        panel: $panel,
        intent: $intent,
        work: fn (): ReceiptCompletion => new ReceiptCompletion(
            outcome: ReceiptCode::Created,
            resourceType: 'message',
            resourceId: 'message-1',
        ),
    );

    $replayed = $store->execute(
        panel: $panel,
        intent: $intent,
        work: fn (): ReceiptCompletion => new ReceiptCompletion(
            outcome: ReceiptCode::Created,
            resourceType: 'message',
            resourceId: 'message-2',
        ),
    );

    expect($created->code)->toBe(ReceiptCode::Created)
        ->and($replayed->code)->toBe(ReceiptCode::Replayed)
        ->and($replayed->receipt?->resource_id)->toBe('message-1')
        ->and(OperationReceipt::query()->count())->toBe(1);

    OperationReceipt::query()->where('client_key', 'version-key')->update(['fingerprint_version' => 2]);

    $conflict = $store->execute(
        panel: $panel,
        intent: $intent,
        work: fn (): ReceiptCompletion => new ReceiptCompletion(
            outcome: ReceiptCode::Created,
            resourceType: 'message',
            resourceId: 'message-3',
        ),
    );

    expect($conflict->code)->toBe(ReceiptCode::FingerprintVersion)
        ->and(OperationReceipt::query()->count())->toBe(1)
        ->and(OperationReceipt::query()->value('fingerprint_version'))->toBe(2)
        ->and(OperationReceipt::query()->value('resource_id'))->toBe('message-1');

    try {
        $store->execute(
            panel: $panel,
            intent: versionIntent(key: 'unknown-key', body: 'other', version: 9),
            work: fn (): ReceiptCompletion => new ReceiptCompletion(
                outcome: ReceiptCode::Created,
                resourceType: 'message',
                resourceId: 'message-9',
            ),
        );
        expect(false)->toBeTrue();
    } catch (UnknownFingerprintVersionException $exception) {
        expect($exception->getMessage())->toBe('Fingerprint version is not supported.')
            ->and($exception->getMessage())->not->toContain('9');
    }

    config()->set('chatom.idempotency.ttl', 1);

    expect(OperationReceipt::query()->where('client_key', 'unknown-key')->exists())->toBeFalse()
        ->and(FingerprintVersions::supports(1))->toBeTrue()
        ->and(OperationFingerprint::version1(['body' => 'stable'])->version)->toBe(1)
        ->and(ConfigurationCompiler::compile(config('chatom'))->digest)->not->toBe('');
});

function versionPanel(): Panel
{
    return app(PanelRegistry::class)->get('default');
}

function versionIntent(string $key, string $body, int $version = 1): ReceiptIntent
{
    $fingerprint = $version === 1
        ? OperationFingerprint::version1(['body' => $body, 'target' => 'channel:1'])
        : OperationFingerprint::fromDigest($version, hash('sha256', 'version-'.$version.'-'.$body));

    return new ReceiptIntent(
        actorNamespace: 'user',
        actorId: 'actor-1',
        operation: 'message.send',
        targetKey: 'channel:1',
        clientKey: $key,
        fingerprint: $fingerprint,
    );
}
