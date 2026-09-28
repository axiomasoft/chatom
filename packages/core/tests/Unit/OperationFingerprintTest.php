<?php

declare(strict_types=1);

use Chatom\Operations\Internal\Services\OperationFingerprint;

it('sorts object keys and keeps array order in version 1', function (): void {
    $left = OperationFingerprint::version1([
        'b' => 1,
        'a' => ['z' => true, 'm' => false],
        'items' => [2, 1],
    ]);
    $right = OperationFingerprint::version1([
        'items' => [2, 1],
        'a' => ['m' => false, 'z' => true],
        'b' => 1,
    ]);
    $reordered = OperationFingerprint::version1([
        'b' => 1,
        'a' => ['z' => true, 'm' => false],
        'items' => [1, 2],
    ]);

    expect($left->version)->toBe(1)
        ->and($left->digest)->toHaveLength(64)
        ->and($left->digest)->toBe($right->digest)
        ->and($left->matches($right))->toBeTrue()
        ->and($left->digest)->not->toBe($reordered->digest);
});

it('treats a missing field as different from null and does not trim or normalize', function (): void {
    $missing = OperationFingerprint::version1(['body' => 'kept']);
    $presentNull = OperationFingerprint::version1(['body' => 'kept', 'parent' => null]);
    $padded = OperationFingerprint::version1(['body' => ' kept']);
    $composed = OperationFingerprint::version1(['body' => "e\u{0301}"]);
    $precomposed = OperationFingerprint::version1(['body' => 'é']);

    expect($missing->digest)->not->toBe($presentNull->digest)
        ->and($missing->digest)->not->toBe($padded->digest)
        ->and($composed->digest)->not->toBe($precomposed->digest)
        ->and($missing->digest)->toBe(strtolower($missing->digest));
});

it('rejects a non-canonical digest and a version below 1', function (): void {
    expect(fn () => OperationFingerprint::fromDigest(0, str_repeat('a', 64)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => OperationFingerprint::fromDigest(2, 'ABC'))
        ->toThrow(InvalidArgumentException::class);
});
