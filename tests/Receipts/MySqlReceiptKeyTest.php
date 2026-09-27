<?php

declare(strict_types=1);

use Chatom\Contracts\Operations\OperationReceiptStore;
use Chatom\Enums\Operations\ReceiptCode;
use Chatom\Operations\OperationFingerprint;
use Chatom\Operations\ReceiptCompletion;
use Chatom\Operations\ReceiptIntent;
use Chatom\Panels\PanelRegistry;
use Chatom\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(TestCase::class, RefreshDatabase::class);

it('preserves full utf8 receipt keys and replays only the exact six-part identity', function (): void {
    $panel = app(PanelRegistry::class)->get('default');
    $store = app(OperationReceiptStore::class);
    $calls = 0;
    $work = function () use (&$calls): ReceiptCompletion {
        $calls++;

        return new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'resource');
    };
    $long = str_repeat('🙂', 255);
    $make = fn (string $clientKey, ?string $actor = null, string $body = 'same'): ReceiptIntent => new ReceiptIntent(
        actorNamespace: $long, actorId: $actor ?? $long, operation: $long, targetKey: $long,
        clientKey: $clientKey, fingerprint: OperationFingerprint::version1(['body' => $body]),
    );
    expect($store->execute($panel, $make($long), $work)->code)->toBe(ReceiptCode::Created);
    $replayed = $store->execute($panel, $make($long), $work);
    expect($replayed->code)->toBe(ReceiptCode::Replayed)
        ->and($replayed->receipt?->actor_id)->toBe($long)
        ->and($replayed->receipt?->toArray())->not->toHaveKey('receipt_key_hash');
    expect($store->execute($panel, $make($long, body: 'different'), $work)->code)->toBe(ReceiptCode::FingerprintMismatch);
    foreach (['Case', 'case', 'case ', 'é', 'e', 'a:1:b'] as $key) {
        expect($store->execute($panel, $make($key), $work)->code)->toBe(ReceiptCode::Created)
            ->and($store->execute($panel, $make($key), $work)->code)->toBe(ReceiptCode::Replayed);
    }
    expect($store->execute($panel, $make($long, actor: 'another-actor'), $work)->code)->toBe(ReceiptCode::Created)
        ->and($calls)->toBe(8)
        ->and(DB::table($panel->table('receipts'))->count())->toBe(8);
});
