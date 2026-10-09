<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('preserves full utf8 receipt keys and replays only the exact receipt identity', function (): void {
    $space = app(SpaceRegistry::class)->get('default');
    $store = app(IdempotencyReceiptStore::class);
    $calls = 0;
    $work = function () use (&$calls): ReceiptCompletion {
        $calls++;

        return new ReceiptCompletion(outcome: ReceiptCode::Created, resourceType: 'message', resourceId: 'resource');
    };
    $long = str_repeat('🙂', 255);
    $make = fn (string $clientKey, ?string $actor = null, string $body = 'same'): ReceiptIntent => new ReceiptIntent(
        actor: ActorRef::of('user', $actor ?? str_repeat('a', 64)), operation: str_repeat('🙂', 64), targetKey: $long,
        clientKey: $clientKey, fingerprint: OperationFingerprint::version1(['body' => $body]),
    );
    expect($store->execute($space, $make($long), $work)->code)->toBe(ReceiptCode::Created);
    $replayed = $store->execute($space, $make($long), $work);
    expect($replayed->code)->toBe(ReceiptCode::Replayed)
        ->and($replayed->receipt?->actor_id)->toBe(str_repeat('a', 64))
        ->and($replayed->receipt?->toArray())->not->toHaveKey('receipt_key_hash');
    expect($store->execute($space, $make($long, body: 'different'), $work)->code)->toBe(ReceiptCode::FingerprintMismatch);
    foreach (['Case', 'case', 'case ', 'é', 'e', 'a:1:b'] as $key) {
        expect($store->execute($space, $make($key), $work)->code)->toBe(ReceiptCode::Created)
            ->and($store->execute($space, $make($key), $work)->code)->toBe(ReceiptCode::Replayed);
    }
    expect($store->execute($space, $make($long, actor: 'another-actor'), $work)->code)->toBe(ReceiptCode::Created)
        ->and($calls)->toBe(8)
        ->and(DB::table($space->table('receipts'))->count())->toBe(8);
});
