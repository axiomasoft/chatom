<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\UnknownFingerprintVersionException;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Operations\Internal\Services\FingerprintVersions;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('replays a stored version 1 digest and rejects an unknown version without writing', function (): void {
    $store = app(IdempotencyReceiptStore::class);
    $space = versionSpace();
    $intent = versionIntent(key: 'version-key', body: 'stable');

    $created = $store->execute(
        space: $space,
        intent: $intent,
        work: fn (): ReceiptCompletion => new ReceiptCompletion(
            outcome: ReceiptCode::Created,
            resourceType: 'message',
            resourceId: 'message-1',
        ),
    );

    $replayed = $store->execute(
        space: $space,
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
        ->and(IdempotencyReceipt::query()->count())->toBe(1);

    IdempotencyReceipt::query()->where('client_key', 'version-key')->update(['fingerprint_version' => 2]);

    $conflict = $store->execute(
        space: $space,
        intent: $intent,
        work: fn (): ReceiptCompletion => new ReceiptCompletion(
            outcome: ReceiptCode::Created,
            resourceType: 'message',
            resourceId: 'message-3',
        ),
    );

    expect($conflict->code)->toBe(ReceiptCode::FingerprintVersion)
        ->and(IdempotencyReceipt::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->value('fingerprint_version'))->toBe(2)
        ->and(IdempotencyReceipt::query()->value('resource_id'))->toBe('message-1');

    try {
        $store->execute(
            space: $space,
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

    ChatomConfig::set('chatom.idempotency.ttl', 1);

    expect(IdempotencyReceipt::query()->where('client_key', 'unknown-key')->exists())->toBeFalse()
        ->and(FingerprintVersions::supports(1))->toBeTrue()
        ->and(OperationFingerprint::version1(['body' => 'stable'])->version)->toBe(1)
        ->and(app(RuntimeDefinitions::class)->digest)->not->toBe('');
});

function versionSpace(): Space
{
    return app(SpaceRegistry::class)->get('default');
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
