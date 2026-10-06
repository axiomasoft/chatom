<?php

declare(strict_types=1);

use Chatom\Bench\Dataset\DeterministicId;

it('reproduces the worked example of the dossier', function (): void {
    expect(DeterministicId::uuid7(20261006, 'message', 0))->toBe('019b76da-a800-75ad-bf4e-e5c93be374fd');
});

it('is deterministic, uuid-shaped and ordered by ordinal', function (): void {
    $first = DeterministicId::uuid7(20261006, 'message', 0);
    $next = DeterministicId::uuid7(20261006, 'message', 1);

    expect($first)->toHaveLength(36)
        ->and($first)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and(DeterministicId::uuid7(20261006, 'message', 0))->toBe($first)
        ->and($next > $first)->toBeTrue()
        ->and($first[19])->toBeIn(['8', '9', 'a', 'b']);
});

it('separates kinds and seeds', function (): void {
    expect(DeterministicId::uuid7(20261006, 'user', 5))->not->toBe(DeterministicId::uuid7(20261006, 'channel', 5))
        ->and(DeterministicId::uuid7(1, 'user', 5))->not->toBe(DeterministicId::uuid7(2, 'user', 5));
});

it('keeps ids ordered by ordinal', function (): void {
    $previous = '';

    foreach ([0, 1, 255, 65535, 5_000_000] as $n) {
        $id = DeterministicId::uuid7(20261006, 'message', $n);
        expect($id > $previous)->toBeTrue();
        $previous = $id;
    }
});
